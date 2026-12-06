<?php
declare(strict_types=1);

namespace OJ\EssayInterview;

/** Adjust student-facing tone while preserving the task defined by the approved question. */
final class TeacherPersona
{
    private const VOICES = [
        'calm' => '학생에게 차분한 해요체로 말하세요.',
        'formal' => '학생에게 격식 있는 존댓말(합니다·하십시오)로 말하세요.',
        'friendly' => '학생에게 다정하고 존중하는 반말(해·해 볼래?)로 말하세요. 과장된 칭찬이나 별명은 쓰지 마세요.',
    ];

    // Equivalent endings, in calm / formal / friendly order. Longer endings take precedence.
    private const ENDINGS = [
        ['말해 볼래요', '말해 보시겠습니까', '말해 볼래'],
        ['줄래요', '주시겠습니까', '줄래'],
        ['볼래요', '보시겠습니까', '볼래'],
        ['겠어요', '겠습니까', '겠어'],
        ['무엇일까요', '무엇이라고 생각합니까', '무엇일까'],
        ['어디일까요', '어디라고 생각합니까', '어디일까'],
        ['있을까요', '있겠습니까', '있을까'],
        ['없을까요', '없겠습니까', '없을까'],
        ['어떨까요', '어떻겠습니까', '어떨까'],
        ['달라질까요', '달라지겠습니까', '달라질까'],
        ['생길까요', '생기겠습니까', '생길까'],
        ['통할까요', '통하겠습니까', '통할까'],
        ['나타날까요', '나타나겠습니까', '나타날까'],
        ['일어날까요', '일어나겠습니까', '일어날까'],
        ['다를까요', '다르겠습니까', '다를까'],
        ['될까요', '되겠습니까', '될까'],
        ['볼까요', '보겠습니까', '볼까'],
        ['중요한가요', '중요합니까', '중요하니'],
        ['필요한가요', '필요합니까', '필요하니'],
        ['확실한가요', '확실합니까', '확실하니'],
        ['그런가요', '그렇습니까', '그러니'],
        ['건가요', '겁니까', '거야'],
        ['다른가요', '다릅니까', '다르니'],
        ['인가요', '입니까', '이니'],
        ['있나요', '있습니까', '있니'],
        ['없나요', '없습니까', '없니'],
        ['되나요', '됩니까', '되니'],
        ['하나요', '합니까', '하니'],
        ['했나요', '했습니까', '했니'],
        ['졌나요', '졌습니까', '졌니'],
        ['싶나요', '싶습니까', '싶니'],
        ['았나요', '았습니까', '았니'],
        ['었나요', '었습니까', '었니'],
        ['보이나요', '보입니까', '보이니'],
        ['일어나나요', '일어납니까', '일어나니'],
        ['맞나요', '맞습니까', '맞니'],
        ['주세요', '주십시오', '줘'],
        ['보세요', '보십시오', '봐'],
        ['하세요', '하십시오', '해 봐'],
        ['괜찮아요', '괜찮습니다', '괜찮아'],
        ['있어요', '있습니다', '있어'],
        ['없어요', '없습니다', '없어'],
        ['돼요', '됩니다', '돼'],
        ['볼게요', '보겠습니다', '볼게'],
        ['차례예요', '차례입니다', '차례야'],
    ];

    public static function voice(string $tone): string
    {
        return self::VOICES[$tone] ?? '';
    }

    /** Only the subject is relevant to authoring; a tone must never shape a rubric or a question plan. */
    public static function subject(array $policy): array
    {
        return isset(self::VOICES[$policy['tone'] ?? '']) ? ['subject' => $policy['subject'] ?? '교과 공통'] : [];
    }

    public static function question(string $canonical, string $tone): string
    {
        return self::render($canonical, $tone);
    }

    /** A help card or student quote must never be rewritten. Use this only for the teacher's own reply. */
    public static function reply(string $canonical, string $tone): string
    {
        return self::render($canonical, $tone);
    }

    private static function render(string $canonical, string $tone): string
    {
        $index = array_search($tone, array_keys(self::VOICES), true);
        if ($index === false || trim($canonical) === '') {
            return $canonical;
        }
        $endings = [];
        foreach (self::ENDINGS as $forms) {
            foreach ($forms as $form) {
                $endings[$form] ??= $forms[$index];
            }
        }
        // Acknowledgements and tentative questions can have several natural source endings for one
        // target form. These are directional, so an already formal sentence is never reverse-guessed.
        if ($tone === 'formal') {
            $endings += [
                '점을 알고 있군요' => '점을 짚어 주셨습니다', '다르게 생각했군요' => '다르게 보셨습니다',
                '해야 할까요' => '해야 합니까', '필요할까요' => '필요합니까', '중요할까요' => '중요합니까',
                '가능할까요' => '가능합니까', '할까요' => '하겠습니까', '일까요' => '입니까',
                '는군요' => '는 것으로 이해했습니다', '는구나' => '는 것으로 이해했습니다',
                '이군요' => '이라고 이해했습니다', '이네요' => '이라고 이해했습니다',
                '보이네요' => '보이는 것으로 이해했습니다', '하네요' => '하는 것으로 이해했습니다',
                '되네요' => '되는 것으로 이해했습니다',
            ];
            foreach (['있', '없', '했', '됐', '졌', '었', '았', '같', '그렇', '않'] as $stem) {
                foreach (['군요', '네요', '구나'] as $ending) {
                    $endings[$stem . $ending] = $stem . '다고 이해했습니다';
                }
            }
        } elseif ($tone === 'friendly') {
            $endings['까요'] = '까';
            $endings['래요'] = '래';
            $endings['군요'] = '구나';
            $endings['네요'] = '네';
        } else {
            $endings['구나'] = '군요';
        }
        uksort($endings, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $pattern = '~(?:' . implode('|', array_map(static fn (string $s): string => preg_quote($s, '~'), array_keys($endings))) . ')\z~u';
        // Split only at boundaries outside quotations. Thus a familiar ending in one sentence
        // cannot hide an unconverted acknowledgement, and words inside a citation are never changed.
        $quotes = '"[^"]*"|“[^”]*”|‘[^’]*’|\'[^\']*\'|「[^」]*」|『[^』]*』|`[^`]*`';
        $parts = preg_split('~(?:' . $quotes . ')(*SKIP)(*F)|([.!?。！？]+(?=\s|[가-힣]|$)|\R+)~u', $canonical, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return $canonical;
        }
        $result = '';
        for ($i = 0; $i < count($parts); $i += 2) {
            $boundary = $parts[$i + 1] ?? '';
            $original = trim($parts[$i]);
            if ($original === '' || !preg_match('/\A(\s*)(.*?)(\s*)\z/su', $parts[$i], $segments)) {
                $result .= $parts[$i] . $boundary;
                continue;
            }
            // An unfamiliar authored phrase stays in the teacher's own words without an extra invitation.
            $text = preg_replace_callback($pattern, static fn (array $m): string => $endings[$m[0]], $original);
            $result .= $segments[1] . ($text ?? $original) . $segments[3] . $boundary;
        }
        return $result;
    }
}
