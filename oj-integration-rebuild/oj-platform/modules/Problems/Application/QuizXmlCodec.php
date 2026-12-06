<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Application;

use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemId;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemXmlIssue;
use CodingPanda\OjPlatform\Modules\Problems\Domain\QuizChoice;
use CodingPanda\OjPlatform\Modules\Problems\Domain\QuizDefinition;
use CodingPanda\OjPlatform\Modules\Problems\Domain\QuizQuestion;
use CodingPanda\OjPlatform\Modules\Problems\Domain\QuizResultPolicy;
use CodingPanda\OjPlatform\Modules\Problems\Domain\QuizXmlItem;
use DOMDocument;
use DOMElement;
use DomainException;
use InvalidArgumentException;
use XMLWriter;

final class QuizXmlCodec
{
    public const MAX_BYTES = 20971520;
    public const MAX_ITEMS = 50;

    /** @return array{items:list<QuizXmlItem>,issues:list<ProblemXmlIssue>} */
    public function decode(string $xml): array
    {
        if ($xml === '' || strlen($xml) > self::MAX_BYTES || str_contains($xml, "\0") || preg_match('//u', $xml) !== 1) {
            throw new DomainException('퀴즈 XML은 20MB 이하의 UTF-8 문서여야 합니다.');
        }
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $xml) === 1) {
            throw new DomainException('DOCTYPE과 외부 엔터티가 포함된 XML은 가져올 수 없습니다.');
        }
        if (preg_match('/\A(?:\xEF\xBB\xBF)?<\?xml\b[^?]*\bencoding\s*=\s*(["\'])([^"\']+)\1/i', $xml, $encoding) === 1
            && strcasecmp($encoding[2], 'UTF-8') !== 0) {
            throw new DomainException('퀴즈 XML의 인코딩 선언은 UTF-8이어야 합니다.');
        }
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $document = new DOMDocument('1.0', 'UTF-8');
        try { $loaded = $document->loadXML($xml, LIBXML_NONET | LIBXML_NOCDATA | LIBXML_COMPACT); }
        finally { libxml_clear_errors(); libxml_use_internal_errors($previous); }
        if (! $loaded || $document->doctype !== null) { throw new DomainException('퀴즈 XML 문법을 확인해 주세요.'); }
        $root = $document->documentElement;
        if ($root?->tagName === 'item') { $nodes = [$root]; }
        elseif ($root?->tagName === 'OJquizzes' && in_array($root->getAttribute('version'), ['', '1.0'], true)) {
            $nodes = $this->children($root, 'item');
        } else { throw new DomainException('OJquizzes version="1.0" 또는 item 형식의 퀴즈 XML이 필요합니다.'); }
        if ($nodes === [] || count($nodes) > self::MAX_ITEMS) {
            throw new DomainException('한 번에 가져올 수 있는 퀴즈는 1개부터 50개까지입니다.');
        }
        $items = [];
        $issues = [];
        $seed = hash('sha256', $xml);
        foreach ($nodes as $index => $node) {
            try { $items[] = $this->item($node, $index, $seed); }
            catch (DomainException | InvalidArgumentException $error) {
                $rawId = trim($this->children($node, 'problem_id')[0]->textContent ?? '');
                $rawTitle = trim($this->children($node, 'title')[0]->textContent ?? '');
                $id = preg_match('/^[1-9][0-9]{0,9}$/D', $rawId) === 1 && (int) $rawId <= 2147483647 ? (int) $rawId : null;
                $issues[] = new ProblemXmlIssue($index, $id, strlen($rawTitle) <= 191 ? $rawTitle : '', $error->getMessage());
            }
        }
        return ['items' => $items, 'issues' => $issues];
    }

    private function item(DOMElement $node, int $index, string $seed): QuizXmlItem
    {
        $problemId = new ProblemId($this->integer($this->text($node, 'problem_id', 10), 1, 2147483647, '연결 문제 번호'));
        $settings = $this->one($node, 'settings');
        $policy = QuizResultPolicy::tryFrom($settings?->hasAttribute('result_policy') ? $settings->getAttribute('result_policy') : 'full');
        if ($policy === null) { throw new DomainException('퀴즈 결과 공개 정책이 올바르지 않습니다.'); }
        $at = $settings?->getAttribute('results_available_at') ?: null;
        if ($at !== null) {
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $at, new \DateTimeZone('UTC'));
            if ($date === false || $date->format('Y-m-d\TH:i:s\Z') !== $at) {
                throw new DomainException('결과 공개 시각은 UTC 형식(2026-11-19T09:00:00Z)으로 입력해 주세요.');
            }
            $at = $date->format('Y-m-d H:i:s');
        }
        $questionNodes = $this->children($this->one($node, 'questions'), 'question');
        if (count($questionNodes) < 1 || count($questionNodes) > 50) {
            throw new DomainException('퀴즈 문항은 1개부터 50개까지 필요합니다.');
        }
        $questions = [];
        foreach ($questionNodes as $position => $question) {
            $questionSeed = $seed . ':' . $index . ':' . $position;
            $type = $question->getAttribute('type');
            if (! in_array($type, ['single_choice', 'multi_choice', 'short_answer'], true)) {
                throw new DomainException('문항 유형은 single_choice, multi_choice, short_answer 중 하나여야 합니다.');
            }
            $points = $question->hasAttribute('points') ? trim($question->getAttribute('points')) : '1';
            if (preg_match('/^\d{1,5}(?:\.\d{1,2})?$/D', $points) !== 1 || ! is_finite((float) $points)) {
                throw new DomainException('문항 배점은 소수 둘째 자리까지의 양수여야 합니다.');
            }
            $choiceNodes = $this->children($this->one($question, 'choices'), 'choice');
            if (count($choiceNodes) > 8) { throw new DomainException('선택지는 문항당 최대 8개입니다.'); }
            $choices = [];
            foreach ($choiceNodes as $choicePosition => $choice) {
                $choices[] = new QuizChoice(0, $this->key($choice, $questionSeed . ':choice:' . $choicePosition),
                    $choice->hasAttribute('label') ? $choice->getAttribute('label') : (string) ($choicePosition + 1), $this->rich($choice, 'body'),
                    $this->boolean($choice, 'correct', false),
                    $this->integer($choice->hasAttribute('order') ? $choice->getAttribute('order') : (string) ($choicePosition + 1), 1, 10000, '선택지 순서'),
                    $this->boolean($choice, 'enabled', true));
            }
            $answerNodes = $this->children($this->one($question, 'answers'), 'answer');
            if (count($answerNodes) > 20) { throw new DomainException('단답형 인정 답안은 최대 20개입니다.'); }
            $answers = [];
            foreach ($answerNodes as $answer) { $answers[] = $this->value($answer, 191); }
            $explanation = $this->rich($question, 'explanation');
            $questions[] = new QuizQuestion(0, $this->key($question, $questionSeed), $this->text($question, 'title', 191),
                $this->rich($question, 'body'), $type, $explanation === '' ? null : $explanation, (float) $points,
                $this->integer($question->hasAttribute('order') ? $question->getAttribute('order') : (string) ($position + 1), 1, 10000, '문항 순서'),
                $this->boolean($question, 'enabled', true), $choices, $answers);
        }
        return new QuizXmlItem($index, $problemId, new QuizDefinition($this->text($node, 'title', 191),
            $this->rich($node, 'description'),
            $this->integer($settings?->hasAttribute('attempt_limit') ? $settings->getAttribute('attempt_limit') : '1', 1, 20, '응시 횟수'), $policy, $at,
            $this->boolean($settings, 'public_statistics', false), $this->boolean($settings, 'protect_published', true),
            $this->boolean($settings, 'enabled', true), $questions));
    }

    /** @param list<QuizXmlItem> $items */
    public function encode(array $items): string
    {
        if ($items === [] || count($items) > self::MAX_ITEMS) { throw new DomainException('내보낼 퀴즈는 1개부터 50개까지 선택해 주세요.'); }
        $writer = new XMLWriter();
        $writer->openMemory();
        $writer->setIndent(true);
        $writer->startDocument('1.0', 'UTF-8');
        $writer->startElement('OJquizzes');
        $writer->writeAttribute('version', '1.0');
        foreach ($items as $item) {
            if (! $item instanceof QuizXmlItem) { throw new DomainException('내보낼 퀴즈 XML 항목이 올바르지 않습니다.'); }
            $definition = $item->definition();
            $this->assertXmlText($definition->title());
            $this->assertXmlText($definition->description());
            foreach ($definition->questions() as $question) {
                if (! is_finite($question->points()) || abs($question->points() - round($question->points(), 2)) > 0.0000001) {
                    throw new DomainException('소수 둘째 자리를 초과한 문항 배점은 수정한 뒤 XML로 내보내 주세요.');
                }
                foreach ([$question->title(), $question->body(), $question->explanation() ?? '', ...$question->acceptedAnswers()] as $text) {
                    $this->assertXmlText($text);
                }
                foreach ($question->choices() as $choice) {
                    $this->assertXmlText($choice->label());
                    $this->assertXmlText($choice->body());
                }
            }
            $writer->startElement('item');
            $writer->writeElement('problem_id', (string) $item->problemId()->value());
            $writer->writeElement('title', $definition->title());
            $writer->writeElement('description', $definition->description());
            $writer->startElement('settings');
            foreach (['attempt_limit' => (string) $definition->attemptLimit(), 'result_policy' => $definition->resultPolicy()->value,
                'public_statistics' => $definition->publicStatistics() ? '1' : '0',
                'protect_published' => $definition->protectPublished() ? '1' : '0', 'enabled' => $definition->isEnabled() ? '1' : '0'] as $name => $value) {
                $writer->writeAttribute($name, $value);
            }
            if ($definition->resultsAvailableAt() !== null) {
                $writer->writeAttribute('results_available_at', str_replace(' ', 'T', $definition->resultsAvailableAt()) . 'Z');
            }
            $writer->endElement();
            $writer->startElement('questions');
            foreach ($definition->questions() as $question) {
                $writer->startElement('question');
                foreach (['key' => $question->key(), 'type' => $question->type(), 'points' => number_format($question->points(), 2, '.', ''),
                    'order' => (string) $question->sortOrder(), 'enabled' => $question->isEnabled() ? '1' : '0'] as $name => $value) { $writer->writeAttribute($name, $value); }
                $writer->writeElement('title', $question->title());
                $writer->writeElement('body', $question->body());
                if ($question->explanation() !== null) { $writer->writeElement('explanation', $question->explanation()); }
                if ($question->type() === 'short_answer') {
                    $writer->startElement('answers');
                    foreach ($question->acceptedAnswers() as $answer) { $writer->writeElement('answer', $answer); }
                    $writer->endElement();
                } else {
                    $writer->startElement('choices');
                    foreach ($question->choices() as $choice) {
                        $writer->startElement('choice');
                        foreach (['key' => $choice->key(), 'label' => $choice->label(), 'correct' => $choice->isCorrect() ? '1' : '0',
                            'order' => (string) $choice->sortOrder(), 'enabled' => $choice->isEnabled() ? '1' : '0'] as $name => $value) { $writer->writeAttribute($name, $value); }
                        $writer->writeElement('body', $choice->body());
                        $writer->endElement();
                    }
                    $writer->endElement();
                }
                $writer->endElement();
            }
            $writer->endElement();
            $writer->endElement();
        }
        $writer->endElement();
        $writer->endDocument();
        $xml = $writer->outputMemory();
        if (strlen($xml) > self::MAX_BYTES) { throw new DomainException('내보낼 퀴즈 XML이 20MB를 초과합니다.'); }
        return $xml;
    }

    /** @return list<DOMElement> */
    private function children(?DOMElement $node, string $name): array
    {
        $children = [];
        foreach ($node?->childNodes ?? [] as $child) {
            if ($child instanceof DOMElement && $child->tagName === $name) { $children[] = $child; }
        }
        return $children;
    }

    private function one(DOMElement $node, string $name): ?DOMElement
    {
        $children = $this->children($node, $name);
        if (count($children) > 1) { throw new DomainException($name . ' 요소를 중복해서 사용할 수 없습니다.'); }
        return $children[0] ?? null;
    }

    private function text(DOMElement $node, string $name, int $limit = 1048576): string
    {
        $child = $this->one($node, $name);
        return $child === null ? '' : $this->value($child, $limit);
    }

    private function value(DOMElement $node, int $limit): string
    {
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement) { throw new DomainException($node->tagName . '의 HTML은 CDATA 또는 XML 엔터티로 작성해 주세요.'); }
        }
        if (strlen($node->textContent) > $limit) { throw new DomainException($node->tagName . ' 내용이 너무 깁니다.'); }
        return $node->textContent;
    }

    private function rich(DOMElement $node, string $name): string
    {
        $text = $this->text($node, $name);
        return function_exists('wp_kses_post') ? wp_kses_post($text) : $text;
    }

    private function integer(string $value, int $min, int $max, string $label): int
    {
        $value = trim($value);
        if (preg_match('/^[0-9]{1,10}$/D', $value) !== 1 || (int) $value < $min || (int) $value > $max) {
            throw new DomainException($label . ' 값이 올바르지 않습니다.');
        }
        return (int) $value;
    }

    private function boolean(?DOMElement $node, string $attribute, bool $default): bool
    {
        if ($node === null || ! $node->hasAttribute($attribute)) { return $default; }
        return match ($node->getAttribute($attribute)) {
            '1', 'true' => true, '0', 'false' => false,
            default => throw new DomainException($attribute . ' 값은 1 또는 0이어야 합니다.'),
        };
    }

    private function key(DOMElement $node, string $seed): string
    {
        if ($node->hasAttribute('key')) {
            $key = $node->getAttribute('key');
            if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $key) !== 1) {
                throw new DomainException('문항과 선택지의 key는 UUID 형식이어야 합니다.');
            }
            return $key;
        }
        $hex = hash('sha256', 'oj-platform.quiz-xml.' . $seed);
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-5' . substr($hex, 13, 3)
            . '-8' . substr($hex, 17, 3) . '-' . substr($hex, 20, 12);
    }

    private function assertXmlText(string $text): void
    {
        if (preg_match('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', $text) !== 0) {
            throw new DomainException('퀴즈에 XML로 저장할 수 없는 제어 문자가 있습니다. 내용을 수정해 주세요.');
        }
    }
}
