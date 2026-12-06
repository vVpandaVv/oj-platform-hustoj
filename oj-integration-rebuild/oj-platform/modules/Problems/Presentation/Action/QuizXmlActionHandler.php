<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Presentation\Action;

use CodingPanda\OjPlatform\Kernel\Error\ErrorReporter;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionHandler;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse;
use CodingPanda\OjPlatform\Modules\Auth\Contract\ActionAccessGuard;
use CodingPanda\OjPlatform\Modules\Auth\Contract\ActionResponse;
use CodingPanda\OjPlatform\Modules\Problems\Application\QuizXmlService;
use CodingPanda\OjPlatform\Ui\Component\SiteDateFormatter;
use CodingPanda\OjPlatform\Ui\Message\MessageTone;
use CodingPanda\OjPlatform\Ui\Message\UiMessage;
use DomainException;
use InvalidArgumentException;
use Throwable;

final class QuizXmlActionHandler implements ActionHandler
{
    public const PATH = '/oj-console/quizzes/xml';

    public function __construct(
        private readonly QuizXmlService $xml,
        private readonly ActionAccessGuard $guard,
        private readonly ActionResponse $responses,
        private readonly ErrorReporter $errors,
        private readonly SiteDateFormatter $dates = new SiteDateFormatter()
    ) {}

    public function handle(HttpRequest $request): HttpResponse
    {
        $actor = 0;
        try {
            $actor = $this->guard->authenticatedActor('oj_quiz_xml', $request)->userId();
            $operation = $request->bodyString('operation');
            if ($operation === 'preview') {
                $file = $request->file('quiz_xml_file');
                if ($file === null || ! $file->isSuccessful()) { throw new DomainException('분석할 퀴즈 XML 파일을 선택해 주세요.'); }
                $preview = $this->xml->previewUpload($actor, $file->clientName(), $file->temporaryPath(), $file->size(), $request->bodyBool('allow_overwrite'));
                return $this->responses->redirect(self::PATH . '?draft=' . rawurlencode($preview['reference']),
                    new UiMessage('quiz.xml_preview', MessageTone::Success, '퀴즈 XML 분석 완료', '항목별 검사 결과를 확인하고 가져올 퀴즈를 선택해 주세요.'), $actor);
            }
            if ($operation === 'apply') {
                $reference = $this->xml->apply($actor, $request->bodyString('draft_reference'), $request->bodyIntList('selected_indexes'));
                $rows = $this->xml->result($actor, $reference);
                $failed = count(array_filter($rows, static fn (array $row): bool => $row['status'] === 'failed'));
                return $this->responses->redirect(self::PATH . '?result=' . rawurlencode($reference), new UiMessage(
                    'quiz.xml_applied', $failed > 0 ? MessageTone::Warning : MessageTone::Success,
                    $failed > 0 ? '퀴즈 XML 일부 저장' : '퀴즈 XML 저장 완료',
                    '초안 저장 ' . (count($rows) - $failed) . '개, 실패 ' . $failed . '개입니다.'), $actor);
            }
            if ($operation === 'export') {
                $content = $this->xml->export($actor, $request->bodyString('problem_selection'), $request->bodyString('source', 'latest'));
                return new HttpResponse(200, ['Content-Type' => 'application/xml; charset=UTF-8',
                    'Content-Disposition' => 'attachment; filename="oj-quizzes-' . $this->dates->formatTimestamp(time(), 'Ymd-His') . '.xml"',
                    'Content-Length' => (string) strlen($content), 'Cache-Control' => 'private, no-store, max-age=0', 'X-Content-Type-Options' => 'nosniff'], $content);
            }
            throw new DomainException('퀴즈 XML 작업 종류가 올바르지 않습니다.');
        } catch (DomainException | InvalidArgumentException $error) {
            $message = $error->getMessage();
        } catch (Throwable $error) {
            $this->errors->report($error);
            $message = '퀴즈 XML 작업을 완료하지 못했습니다. 시스템 상태를 확인해 주세요.';
        }
        return $this->responses->redirect(self::PATH, new UiMessage('quiz.xml_rejected', MessageTone::Danger, '퀴즈 XML 작업 실패', $message), $actor);
    }
}
