<?php
declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\AI\Domain;

use InvalidArgumentException;

final class ChatScreenPolicy
{
    public const FIELDS = ['list' => '목록의 공지·문제·애드온 자료 제목', 'body' => '문제 본문·입출력·힌트',
        'addon' => '애드온 상세 자료', 'workspace' => '학생이 선택한 실습 상태',
        'code' => '본인 코드·실행 진단', 'level' => '학습 수준'];

    public function __construct(public readonly array $blocked = [], public readonly array $excluded = [], public readonly array $guideOnly = [])
    {
        if (count($blocked)+count($guideOnly) > 100 || array_diff($excluded, array_keys(self::FIELDS)) !== []) {
            throw new InvalidArgumentException('차단 경로 또는 제외할 데이터 항목을 확인하세요.');
        }
        foreach (array_merge($blocked,$guideOnly) as $rule) {
            if (!is_string($rule) || !self::validPath($rule)) {
                throw new InvalidArgumentException('차단 경로는 /로 시작하는 사이트 경로만 입력하세요. 쿼리 문자열은 입력하지 않습니다.');
            }
        }
    }

    public static function validPath(string $path): bool
    {
        return strlen($path) <= 320 && preg_match('~^/(?:[A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]+)*)?$~D', $path) === 1;
    }

    public function denies(string $path): bool { return $this->matches($this->blocked,$path); }
    public function limits(string $path): bool { return $this->matches($this->guideOnly,$path); }

    private function matches(array $rules,string $path): bool
    {
        foreach ($rules as $rule) {
            if ($path === $rule || ($rule !== '/' && str_starts_with($path, $rule . '/'))) { return true; }
        }
        return false;
    }

    public function allows(string $field): bool { return !in_array($field, $this->excluded, true); }

    public function revision(): string { return hash('sha256', json_encode([$this->blocked, $this->excluded,$this->guideOnly], JSON_THROW_ON_ERROR)); }

    /** Only platform-owned descriptions; never derive general page text from account data or form controls. */
    public function guide(string $path): array
    {
        $parts = explode('/', trim($path, '/'));
        $labels = ['' => '홈', 'problems' => '문제 목록', 'classes' => '수업', 'groups' => '그룹',
            'quizzes' => '퀴즈', 'submit' => '코드 제출', 'submissions' => '제출', 'board' => '게시판',
            'notices' => '공지', 'problem-books' => '문제집', 'learning-spaces' => '학습 공간',
            'dashboard' => '내 학습', 'ranking' => '랭킹', 'research' => '연구 활동',
            'contests' => '대회·평가', 'messages' => '쪽지', 'oj-console' => '관리자 콘솔',
            'users' => '프로필', 'user-settings' => '계정 설정'];
        $addons = ['edu-games'=>'교육 게임','readcontents-library'=>'읽기자료','learning-materials'=>'학습자료',
            'oj-physical-computing'=>'피지컬컴퓨팅','oj-primm'=>'PRIMM 활동','oj-ml-playgrounds'=>'머신러닝 실습',
            'oj-code-lab'=>'코드 실습실','oj-network-lab'=>'네트워크 실습','oj-logic-lab'=>'논리회로 실습',
            'oj-os-lab'=>'운영체제 실습','oj-concept-lab'=>'개념 체험','oj-ai-dashboard'=>'활동지 평가',
            'teaching-tools'=>'교실 도구','oj-code-arena'=>'코드 아레나','focus-tracker'=>'집중도 요약'];
        $label = $parts[0] === 'oj-addons' ? ($addons[$parts[1]??''] ?? '학습 도구 · ' . ($parts[1] ?? '애드온')) : ($labels[$parts[0]] ?? '사이트 안내');
        $description = match ($path) {
            '/' => '홈에서 내 학습 공간, 최근 제출, 공지를 확인할 수 있습니다. 개인 제출과 명단은 공유하지 않습니다.',
            '/problems' => '문제 목록에서 조건에 맞는 문제를 찾고 제목을 선택해 문제와 공개 예시를 볼 수 있습니다.',
            default => $label . ' 화면입니다. 이 안내에 포함되지 않은 본문·명단·답안이나 현재 실습 상태는 확인할 수 없습니다.',
        };
        return ['title' => $label, 'resource_type' => 'guide', 'sections' => [['label' => '화면 안내', 'kind' => 'text','content' => $description]]];
    }
}
