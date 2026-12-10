<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Settings\Application;

use CodingPanda\OjPlatform\Modules\Settings\Contract\AiProviderException;
use CodingPanda\OjPlatform\Shared\Ai\AiTaskRequest;

final class LearningChatPromptBudget
{
    public const MAX_INPUT_ESTIMATE = 8192;
    public const CONTEXT_MARGIN = 512;
    public const UNSET_OLLAMA_CONTEXT = 4096;

    /** @return array{messages:list<array{role:string,content:string}>,history_reduced:bool} */
    public function prepare(AiTaskPromptFactory $prompts, AiTaskRequest $request, int $maxOutputTokens, ?int $contextTokens): array
    {
        $budget = self::MAX_INPUT_ESTIMATE;
        if ($contextTokens !== null) {
            $budget = min($budget, $contextTokens - $maxOutputTokens - self::CONTEXT_MARGIN);
        }
        $input = $request->input();
        $original = is_array($input['conversation'] ?? null) ? $input['conversation'] : [];
        $withHistory = static fn (array $history): AiTaskRequest => new AiTaskRequest(
            $request->taskType(), $request->contractVersion(), array_replace($input, ['conversation' => $history]), $request->images(), $request->actorUserId()
        );
        $messages = $prompts->messages($withHistory([]));
        if (self::estimate($messages) > $budget) {
            throw new AiProviderException('chat_input_budget_exceeded',
                '현재 질문과 화면 참고 자료가 챗봇 입력 한도를 초과했습니다. 작성 중 코드 첨부를 줄이거나 핵심 부분만 질문해 주세요. 관리자는 작업별 AI 배정의 전체 문맥과 출력 토큰 설정을 확인해 주세요.', false);
        }
        $baseCount = count($messages);
        $turns = []; $pending = null;
        foreach (array_slice($original, -12) as $message) {
            if (! is_array($message)) { $pending = null; continue; }
            if (($message['role'] ?? '') === 'user') { $pending = $message; continue; }
            if (($message['role'] ?? '') === 'assistant' && $pending !== null) { $turns[] = [$pending, $message]; }
            $pending = null;
        }
        $selected = [];
        foreach (array_reverse($turns) as $turn) {
            $candidate = array_merge($turn, $selected);
            $next = $prompts->messages($withHistory($candidate));
            // Keep a contiguous suffix of complete turns, never an orphan reply or a cut code block.
            if (count($next) !== $baseCount + count($candidate) || self::estimate($next) > $budget) { break; }
            $selected = $candidate;
            $messages = $next;
        }
        return ['messages' => $messages, 'history_reduced' => count($selected) < count($original)];
    }

    /** Local sizing heuristic, not a model tokenizer or billable usage measurement. */
    public static function estimate(array $messages): int
    {
        $estimate = 0;
        foreach ($messages as $message) {
            $text = $message['content'];
            $ascii = preg_replace('/[^\x00-\x7F]/u', '', $text);
            if ($ascii === null) {
                throw new AiProviderException('invalid_request', '챗봇 입력의 UTF-8 형식이 올바르지 않습니다.', false);
            }
            $asciiBytes = strlen($ascii);
            $estimate += $asciiBytes + (int) ceil((strlen($text) - $asciiBytes) / 2) + 32;
        }
        return $estimate;
    }
}
