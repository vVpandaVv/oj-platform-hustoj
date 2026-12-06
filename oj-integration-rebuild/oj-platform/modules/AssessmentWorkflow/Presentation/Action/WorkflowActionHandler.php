<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Presentation\Action;

use CodingPanda\OjPlatform\Kernel\Error\ErrorReporter;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionHandler;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse;
use CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Application\WorkflowService;
use CodingPanda\OjPlatform\Modules\Auth\Contract\ActionAccessGuard;
use CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccountProvider;
use CodingPanda\OjPlatform\Modules\Settings\Contract\FeatureFlags;
use DomainException;
use JsonException;
use Throwable;

final class WorkflowActionHandler implements ActionHandler
{
    public const NAME = 'oj_assessment_workflow';

    public function __construct(private readonly WorkflowService $service, private readonly ActionAccessGuard $guard,
        private readonly FeatureFlags $features, private readonly ErrorReporter $errors,
        private readonly CurrentAccountProvider $accounts) {}

    public function handle(HttpRequest $request): HttpResponse
    {
        try {
            // authenticatedActor verifies CSRF and activation; block password-change-only sessions here.
            $actor = $this->guard->authenticatedActor(self::NAME, $request)->userId();
            if ($this->accounts->current()->mustChangePassword()) { throw new DomainException('비밀번호 변경이 필요합니다.'); }
        } catch (Throwable) {
            return self::json(['ok'=>false,'code'=>'access_denied','message'=>'로그인 상태와 요청 인증을 확인하세요.'],403);
        }
        if (!$this->features->isEnabled('assessment_workflow')) {
            return self::json(['ok'=>false,'code'=>'feature_disabled','message'=>'공통 평가 기능이 비활성화되어 있습니다.'],403);
        }
        if ($request->method() !== 'POST') { return self::json(['ok'=>false,'code'=>'method_not_allowed'],405); }
        try {
            $raw = $request->bodyString('command');
            if ($raw === '' || strlen($raw)>1048576) { throw new DomainException('평가 요청의 크기나 형식이 올바르지 않습니다.'); }
            $command = json_decode($raw,true,48,JSON_THROW_ON_ERROR);
            if (!is_array($command) || array_is_list($command)) { throw new DomainException('평가 요청 객체가 필요합니다.'); }
            $this->guard->throttle('assessment_workflow', (string)$actor, 180, 60);
            $result = match ($command['action']??'') {
                'read'=>$this->service->read($actor,$command),
                'ai.routing'=>$this->service->aiRouting($actor,$command['context']??[],(string)($command['task']??'')),
                'report.read'=>$this->service->reportSnapshot($actor,$command['context']??[],(string)($command['version']??'approved')),
                default=>$this->service->execute($actor,$command),
            };
            return self::json(['ok'=>true,'data'=>$result]);
        } catch (JsonException) {
            return self::json(['ok'=>false,'code'=>'invalid_json','message'=>'평가 요청 형식을 확인하세요.'],400);
        } catch (DomainException $error) {
            $status = in_array($error->getCode(),[403,404,409],true) ? $error->getCode() : 400;
            return self::json(['ok'=>false,'code'=>$status===409?'revision_conflict':'assessment_rejected','message'=>$error->getMessage()],$status);
        } catch (Throwable $error) {
            $this->errors->report($error);
            return self::json(['ok'=>false,'code'=>'assessment_unavailable','message'=>'평가 자료를 처리하지 못했습니다. 저장 상태를 다시 조회한 후 같은 작업 ID로 재시도하세요.'],503);
        }
    }

    private static function json(array $value, int $status = 200): HttpResponse
    {
        return new HttpResponse($status,['Content-Type'=>'application/json; charset=UTF-8','Cache-Control'=>'private, no-store',
            'X-Content-Type-Options'=>'nosniff','Referrer-Policy'=>'same-origin'],json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
    }
}
