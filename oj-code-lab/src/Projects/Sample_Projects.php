<?php
/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * Additional permission: see PLATFORM-LINKING-EXCEPTION.txt.
 */
declare(strict_types=1);

namespace OjCodeLab\Projects;

use OjCodeLab\Database\Dataset_Repository;
use WP_Error;

/**
 * Bundled sample templates (visibility=sample, no owner). Teachers copy or
 * assign them; nobody edits them in place. A sample deleted by an operator
 * is not recreated, because restore only adds keys that never existed.
 */
final class Sample_Projects {
    /** Bump when bundled samples gain content existing sites should receive (2: execution check examples, 1.9.0). */
    public const VERSION = '2';
    public const VERSION_OPTION = 'oj_code_lab_sample_projects_version';

    /** Runs only when the bundled sample version changed (one option read otherwise). */
    public static function maybe_sync(): void {
        if (get_option(self::VERSION_OPTION) === self::VERSION) {
            return;
        }
        $synced = self::sync();
        if (! is_wp_error($synced)) {
            update_option(self::VERSION_OPTION, self::VERSION, true);
        }
    }

    /**
     * Adds missing samples, then gives existing samples the bundled execution
     * check when they still have none. Samples are never edited in place, so
     * only the verification setting changes; copies teachers made keep theirs.
     *
     * @return WP_Error|true
     */
    public static function sync(): WP_Error|bool {
        $restored = self::restore_missing();
        if (is_wp_error($restored)) {
            return $restored;
        }
        foreach (self::definitions() as $key => $definition) {
            $sample = Project_Repository::find_sample($key);
            if (is_wp_error($sample)) {
                return $sample;
            }
            if (null === $sample || 'off' !== ($sample['settings']['verification']['mode'] ?? 'off')) {
                continue;
            }
            $verification = self::verification($definition);
            if (is_wp_error($verification)) {
                return $verification;
            }
            if ('off' === $verification['mode']) {
                continue;
            }
            $settings = $sample['settings'];
            $settings['verification'] = $verification;
            $updated = Project_Repository::update($sample['id'], $sample['revision'], array('settings' => $settings));
            if (is_wp_error($updated)) {
                return $updated;
            }
        }
        return true;
    }

    /**
     * The definition's execution check with sample dataset keys resolved to
     * this site's dataset ids. Off when a required sample dataset is missing.
     *
     * @return array<string, mixed>|WP_Error
     */
    private static function verification(array $definition): array|WP_Error {
        $raw = $definition['verification'] ?? null;
        if (! is_array($raw)) {
            return Verification::off();
        }
        $datasets = array();
        foreach ($raw['datasetSamples'] ?? array() as $sample_key) {
            $id = Dataset_Repository::id_for_sample_key($sample_key);
            if (is_wp_error($id)) {
                return $id;
            }
            if (null === $id) {
                return Verification::off();
            }
            $datasets[] = $id;
        }
        unset($raw['datasetSamples']);
        $raw['datasets'] = $datasets;
        $rubric = Project_Schema::rubric($definition['rubric']);
        if (is_wp_error($rubric)) {
            return $rubric;
        }
        return Verification::config($raw, $rubric);
    }

    /** @return WP_Error|true */
    public static function restore_missing(): WP_Error|bool {
        $existing = Project_Repository::sample_keys();
        if (is_wp_error($existing)) {
            return $existing;
        }
        foreach (self::definitions() as $key => $definition) {
            if (in_array($key, $existing, true)) {
                continue;
            }
            $brief = Project_Schema::brief($definition['brief']);
            $rubric = Project_Schema::rubric($definition['rubric']);
            $verification = self::verification($definition);
            if (is_wp_error($verification)) {
                return $verification;
            }
            $settings = Project_Schema::settings($definition['settings'] + array('verification' => $verification));
            $starter = Project_Cells::sanitize_authored($definition['starter'], '스타터');
            $solution = Project_Cells::sanitize_authored($definition['solution'], '예시 답안');
            foreach (array($brief, $rubric, $settings, $starter, $solution) as $value) {
                if (is_wp_error($value)) {
                    return new WP_Error('oj_code_lab_sample_invalid', '예시 프로젝트 「' . $definition['title'] . '」를 준비하지 못했습니다: ' . $value->get_error_message());
                }
            }
            $created = Project_Repository::insert(array(
                'kind' => 'template',
                'sampleKey' => $key,
                'ownerUserId' => 0,
                'visibility' => 'sample',
                'status' => 'active',
                'title' => $definition['title'],
                'summary' => $definition['summary'],
                'brief' => $brief,
                'starter' => $starter,
                'rubric' => $rubric,
                'solution' => $solution,
                'settings' => $settings,
            ));
            if (is_wp_error($created)) {
                return $created;
            }
        }
        return true;
    }

    /*
     * Execution check examples (1.9.0). Setup runs before the learner's cells and
     * feeds input() and fixes random values; checks use expect(). Teachers copy
     * a sample and adapt these as a starting point for their own templates.
     */
    private const GUESS_SETUP = <<<'PY'
# 준비 코드: 학생 코드보다 먼저 한 번 실행됩니다.
# 정답을 42로 고정하고, input()에는 50(큰 수) → 30(작은 수) → 42(정답)를 차례로 넣습니다.
import builtins, random

_inputs = ['50', '30', '42']
_used = 0              # input()이 불린 횟수
_ran_out = False       # 준비한 입력을 다 쓴 뒤에도 input()을 불렀는지
_said = [[]]           # _said[k]: k번째 입력 뒤에 출력된 줄
_randint_calls = []
_real_print = builtins.print

def _fake_randint(a, b):
    _randint_calls.append((a, b))
    return 42

def _fake_input(prompt=''):
    global _used, _ran_out
    if _used >= len(_inputs):
        _ran_out = True
        raise EOFError('준비한 입력을 모두 사용했습니다.')
    _used += 1
    _said.append([])
    return _inputs[_used - 1]

def _recording_print(*args, **kwargs):
    _said[-1].append(' '.join(str(a) for a in args))
    _real_print(*args, **kwargs)

random.randint = _fake_randint
builtins.input = _fake_input
builtins.print = _recording_print
PY;
    private const GUESS_CHECKS = <<<'PY'
# 검증 코드: 학생 코드가 모두 실행된 뒤 실행됩니다.
# expect(이름, 조건, 배점, 실패 안내) — 조건을 lambda로 쓰면 오류도 실패로 기록됩니다.
# 실행 정확성 = 통과한 배점 ÷ 전체 배점(6점)
_out = [list(lines) for lines in _said]  # 검사 결과 줄이 섞이기 전에 학생 출력만 보관

expect('1~100 사이의 정답 만들기', lambda: (1, 100) in _randint_calls, 1,
       'random.randint(1, 100)으로 정답을 만드세요.')
expect('큰 수(50)를 넣으면 힌트 출력', lambda: _used >= 1 and len(_out[1]) > 0, 1,
       '입력한 수가 정답보다 크면 힌트를 출력하세요.')
expect('작은 수(30)에는 다른 힌트 출력', lambda: _used >= 2 and len(_out[2]) > 0 and _out[2] != _out[1], 1,
       '입력한 수가 정답보다 작을 때는 다른 힌트를 출력하세요.')
expect('정답(42)을 맞히면 반복 끝내기', lambda: _used == 3 and not _ran_out and len(_out[3]) > 0, 2,
       '정답을 맞힐 때까지 반복하고, 맞히면 메시지를 출력한 뒤 반복을 끝내세요.')
expect('시도 횟수 세기(3번)', lambda: globals().get('tries') == 3 or any('3' in line for line in _out[3]), 1,
       '정답을 맞히면 시도 횟수(이 확인에서는 3번)를 출력하세요.')
PY;
    private const QUIZ_SETUP = <<<'PY'
# 준비 코드: 학생 코드보다 먼저 한 번 실행됩니다.
# input()이 묻는 문제를 quiz 목록에서 찾아 답합니다.
# 두 번째 문제만 일부러 틀리고, 나머지는 앞뒤 공백·대문자를 섞은 정답을 넣습니다.
import builtins

_asked = []            # 물어본 문제(찾지 못하면 None)
_said = []             # 출력된 줄
_real_print = builtins.print

def _question_for(prompt):
    # input()의 안내 문장을 먼저 보고, 없으면 가장 최근에 출력한 줄부터 찾습니다.
    items = globals().get('quiz')
    for text in [str(prompt)] + _said[::-1][:3]:
        for item in items if isinstance(items, list) else []:
            question = str(item.get('question', '')) if isinstance(item, dict) else ''
            if question and question in text:
                return item
    return None

def _fake_input(prompt=''):
    if len(_asked) >= 20:
        raise EOFError('문제를 20번 넘게 물었습니다.')
    item = _question_for(prompt)
    _asked.append(item)
    if item is None:
        return ''
    if len(_asked) == 2:
        return '모르겠어요'
    return '  ' + str(item.get('answer', '')).upper() + ' '

def _recording_print(*args, **kwargs):
    _said.append(' '.join(str(a) for a in args))
    _real_print(*args, **kwargs)

builtins.input = _fake_input
builtins.print = _recording_print
PY;
    private const QUIZ_CHECKS = <<<'PY'
# 검증 코드: 학생 코드가 모두 실행된 뒤 실행됩니다.
# expect(이름, 조건, 배점, 실패 안내) — 조건을 lambda로 쓰면 오류도 실패로 기록됩니다.
# 실행 정확성 = 통과한 배점 ÷ 전체 배점(6점)
_output = list(_said)  # 검사 결과 줄이 섞이기 전에 학생 출력만 보관

def _score_printed():
    total = len(quiz)
    right = total - 1  # 준비 코드가 두 번째 문제만 틀리게 답함
    score = right / total * 100
    tail = ' '.join(_output[-3:])
    forms = {str(int(score)), str(round(score)), f'{score:.1f}', f'{score:.2f}'}
    return str(right) in tail and any(form in tail for form in forms)

expect('문제 3개 이상을 딕셔너리 리스트로 저장', lambda: isinstance(quiz, list) and len(quiz) >= 3
       and all(isinstance(q, dict) and 'question' in q and 'answer' in q for q in quiz), 1,
       "quiz는 'question'과 'answer' 키를 가진 딕셔너리 3개 이상의 리스트여야 합니다.")
expect('check(): 앞뒤 공백·대소문자 무시', lambda: check('  Print ', 'print') is True and check('PRINT', 'print') is True, 1,
       'strip()과 lower()로 비교하세요.')
expect('check(): 틀린 답은 False', lambda: check('input', 'print') is False, 1)
expect('모든 문제를 차례로 묻기', lambda: len(_asked) == len(quiz) and all(item is not None for item in _asked), 1,
       'input()에 문제 문장을 넣어 모든 문제를 한 번씩 물어보세요.')
expect('맞힌 개수와 점수 출력', _score_printed, 2,
       '마지막에 맞힌 개수와 100점 만점 점수를 출력하세요.')
PY;
    private const PENGUIN_CHECKS = <<<'PY'
# 검증 코드: 학생 코드가 모두 실행된 뒤 실행됩니다.
# 보고서형 과제라 등급 제안 없이 검사 결과만 채점에 참고합니다.
import pandas as _pd

_tables = [v for k, v in list(globals().items())
           if not k.startswith('_') and isinstance(v, (_pd.DataFrame, _pd.Series))]
_frames = [t for t in _tables if isinstance(t, _pd.DataFrame) and 'species' in t.columns]

expect('펭귄 데이터를 DataFrame으로 읽기', lambda: any(len(f) >= 300 for f in _frames), 1,
       '추천 데이터의 펭귄 CSV를 pandas로 읽어 변수(예: df)에 저장하세요.')
expect('부리 길이·몸무게 결측값 처리', lambda: any(len(f) >= 300 and f[['bill_length_mm', 'body_mass_g']].isna().sum().sum() == 0
       for f in _frames), 1, '결측값을 지우거나 채운 DataFrame을 변수에 저장하세요.')
expect('종별 평균 표 만들기', lambda: any({'Adelie', 'Chinstrap', 'Gentoo'} <= set(map(str, t.index)) for t in _tables), 2,
       "groupby('species') 결과를 변수(예: summary)에 저장하세요.")
PY;

    /** @return array<string, array<string, mixed>> */
    public static function definitions(): array {
        return array(
            'number-guess-v1' => array(
                'title' => '숫자 맞추기 게임',
                'summary' => '컴퓨터가 고른 수를 힌트를 보며 맞히는 게임을 만듭니다.',
                'brief' => array(
                    'description' => "컴퓨터가 1부터 100 사이의 수 하나를 고릅니다. 사용자가 수를 입력하면 \"더 큰 수\" 또는 \"더 작은 수\"라고 알려 주고, 맞히면 시도 횟수를 출력하는 게임을 완성하세요.",
                    'goals' => array('random 모듈로 난수를 만든다.', '조건문으로 입력값과 정답을 비교한다.', '반복문으로 정답을 맞힐 때까지 입력을 받는다.'),
                    'difficulty' => 'beginner',
                    'estimatedMinutes' => 45,
                    'steps' => array(
                        array('id' => 's1', 'title' => '정답 만들기', 'body' => '`random.randint()`로 1~100 사이의 정답을 만드세요.', 'hints' => array('`import random` 후 `random.randint(1, 100)`을 사용합니다.')),
                        array('id' => 's2', 'title' => '한 번 비교하기', 'body' => '`input()`으로 수를 받아 정답보다 큰지, 작은지, 같은지 출력하세요.', 'hints' => array('`input()`의 결과는 문자열입니다. `int()`로 바꾸세요.', '`if` / `elif` / `else`를 사용합니다.')),
                        array('id' => 's3', 'title' => '맞힐 때까지 반복하기', 'body' => '정답을 맞힐 때까지 반복하고, 맞히면 시도 횟수를 출력하세요.', 'hints' => array('`while True:`와 `break`를 함께 쓸 수 있습니다.', '반복할 때마다 시도 횟수 변수를 1씩 늘립니다.')),
                        array('id' => 's4', 'title' => '도전: 잘못된 입력 처리', 'body' => '숫자가 아닌 값을 입력해도 프로그램이 멈추지 않게 하세요.', 'hints' => array('`str.isdigit()` 또는 `try` / `except ValueError`를 사용합니다.')),
                    ),
                    'checklist' => array(
                        array('id' => 'k1', 'text' => '정답이 1~100 사이의 난수이다.', 'required' => true),
                        array('id' => 'k2', 'text' => '입력이 정답보다 크거나 작으면 알맞은 힌트를 출력한다.', 'required' => true),
                        array('id' => 'k3', 'text' => '맞히면 시도 횟수를 출력하고 끝난다.', 'required' => true),
                        array('id' => 'k4', 'text' => '숫자가 아닌 입력에도 멈추지 않는다. (도전)', 'required' => false),
                    ),
                    'links' => array(),
                ),
                'rubric' => array('mode' => 'levels', 'criteria' => array(
                    array('id' => 'r-run', 'title' => '기능 완성도', 'levels' => array(
                        array('label' => '충분히 충족', 'points' => 40, 'description' => '난수·힌트·반복·시도 횟수가 모두 올바르게 동작한다.'),
                        array('label' => '대체로 충족', 'points' => 30, 'description' => '핵심 흐름은 동작하지만 한 가지 기능이 빠지거나 틀린다.'),
                        array('label' => '일부 충족', 'points' => 15, 'description' => '한 번 비교까지만 동작한다.'),
                        array('label' => '미충족', 'points' => 0, 'description' => '실행되지 않거나 비교가 동작하지 않는다.'),
                    )),
                    array('id' => 'r-code', 'title' => '코드 가독성', 'levels' => array(
                        array('label' => '충분히 충족', 'points' => 30, 'description' => '의미 있는 변수 이름과 적절한 주석으로 흐름을 읽기 쉽다.'),
                        array('label' => '대체로 충족', 'points' => 20, 'description' => '대부분 읽기 쉽지만 이름이나 구조가 일부 모호하다.'),
                        array('label' => '미충족', 'points' => 5, 'description' => '흐름을 이해하기 어렵다.'),
                    )),
                    array('id' => 'r-reflect', 'title' => '문제 해결 과정과 회고', 'levels' => array(
                        array('label' => '충분히 충족', 'points' => 30, 'description' => '어려웠던 점과 해결 방법을 구체적으로 설명한다.'),
                        array('label' => '대체로 충족', 'points' => 20, 'description' => '과정을 설명하지만 구체성이 부족하다.'),
                        array('label' => '미충족', 'points' => 5, 'description' => '회고가 형식적이다.'),
                    )),
                )),
                'settings' => array('maxSubmissions' => 3, 'solutionRelease' => 'after_due'),
                'verification' => array('mode' => 'browser', 'setup' => self::GUESS_SETUP, 'checks' => self::GUESS_CHECKS,
                    'correctness' => array('criterionId' => 'r-run', 'thresholds' => array(100, 60, 30, 0))),
                'starter' => array(
                    array('id' => 'guide-intro', 'type' => 'text', 'role' => 'guide', 'code' => "# 숫자 맞추기 게임\n\n아래 코드 셀을 완성하세요. 실행 중 입력창이 나타나면 수를 입력합니다."),
                    array('id' => 'work-main', 'type' => 'code', 'role' => 'work', 'code' => "import random\n\nanswer = random.randint(1, 100)\ntries = 0\n\n# 여기에 정답을 맞힐 때까지 반복하는 코드를 작성하세요.\n"),
                    array('id' => 'guide-note', 'type' => 'text', 'role' => 'guide', 'code' => "## 실행해 보며 확인하기\n\n정답보다 큰 수, 작은 수, 같은 수를 차례로 입력해 힌트가 알맞게 나오는지 확인하세요."),
                ),
                'solution' => array(
                    array('id' => 'solution-main', 'type' => 'code', 'role' => 'work', 'code' => "import random\n\nanswer = random.randint(1, 100)\ntries = 0\n\nwhile True:\n    text = input('1~100 사이의 수: ')\n    if not text.isdigit():\n        print('숫자를 입력하세요.')\n        continue\n    guess = int(text)\n    tries += 1\n    if guess < answer:\n        print('더 큰 수입니다.')\n    elif guess > answer:\n        print('더 작은 수입니다.')\n    else:\n        print(f'정답! {tries}번 만에 맞혔습니다.')\n        break\n"),
                ),
            ),
            'quiz-app-v1' => array(
                'title' => '퀴즈 프로그램',
                'summary' => '문제 목록을 반복하며 답을 확인하고 점수를 계산합니다.',
                'brief' => array(
                    'description' => '리스트와 딕셔너리로 퀴즈 문제를 저장하고, 문제를 하나씩 내며 정답 여부와 최종 점수를 알려 주는 프로그램을 만드세요.',
                    'goals' => array('딕셔너리로 문제와 정답을 묶어 저장한다.', '반복문으로 문제 목록을 처리한다.', '점수를 누적해 결과를 출력한다.'),
                    'difficulty' => 'beginner',
                    'estimatedMinutes' => 60,
                    'steps' => array(
                        array('id' => 's1', 'title' => '문제 목록 만들기', 'body' => '`question`과 `answer` 키를 가진 딕셔너리 3개 이상을 리스트에 담으세요.', 'hints' => array('`quiz = [{\'question\': ..., \'answer\': ...}, ...]`')),
                        array('id' => 's2', 'title' => '채점 함수 만들기', 'body' => '사용자 답과 정답이 같으면 `True`를 돌려주는 `check(user, answer)` 함수를 완성하세요. 앞뒤 공백과 대소문자는 무시합니다.', 'hints' => array('`strip()`과 `lower()`를 사용합니다.')),
                        array('id' => 's3', 'title' => '퀴즈 진행하기', 'body' => '문제를 차례로 묻고 맞힌 개수와 점수(100점 만점)를 출력하세요.', 'hints' => array('`for item in quiz:`로 반복합니다.', '점수 = 맞힌 개수 / 전체 문제 수 × 100')),
                    ),
                    'checklist' => array(
                        array('id' => 'k1', 'text' => '문제가 3개 이상 있다.', 'required' => true),
                        array('id' => 'k2', 'text' => '점검 셀이 모두 통과한다.', 'required' => true),
                        array('id' => 'k3', 'text' => '마지막에 점수를 출력한다.', 'required' => true),
                    ),
                    'links' => array(),
                ),
                'rubric' => array('mode' => 'levels', 'criteria' => array(
                    array('id' => 'r-data', 'title' => '자료 구조 활용', 'levels' => array(
                        array('label' => '충분히 충족', 'points' => 30, 'description' => '리스트와 딕셔너리로 문제를 체계적으로 저장한다.'),
                        array('label' => '일부 충족', 'points' => 15, 'description' => '자료를 저장하지만 구조가 일관되지 않다.'),
                        array('label' => '미충족', 'points' => 0, 'description' => '문제를 코드에 직접 반복해 적었다.'),
                    )),
                    array('id' => 'r-logic', 'title' => '채점과 점수 계산', 'levels' => array(
                        array('label' => '충분히 충족', 'points' => 40, 'description' => '채점 함수와 점수 계산이 모두 정확하다.'),
                        array('label' => '대체로 충족', 'points' => 25, 'description' => '대부분 정확하지만 예외 경우를 놓친다.'),
                        array('label' => '미충족', 'points' => 5, 'description' => '채점이나 점수가 틀린다.'),
                    )),
                    array('id' => 'r-reflect', 'title' => '회고', 'levels' => array(
                        array('label' => '충분히 충족', 'points' => 30, 'description' => '설계 이유와 개선점을 구체적으로 설명한다.'),
                        array('label' => '미충족', 'points' => 10, 'description' => '회고가 짧거나 형식적이다.'),
                    )),
                )),
                'settings' => array('maxSubmissions' => 3, 'solutionRelease' => 'after_due'),
                'verification' => array('mode' => 'browser', 'setup' => self::QUIZ_SETUP, 'checks' => self::QUIZ_CHECKS,
                    'correctness' => array('criterionId' => 'r-logic', 'thresholds' => array(100, 50, 0))),
                'starter' => array(
                    array('id' => 'guide-intro', 'type' => 'text', 'role' => 'guide', 'code' => "# 퀴즈 프로그램\n\n1. 문제 목록과 `check()` 함수를 완성합니다.\n2. **점검** 셀을 실행해 함수가 맞는지 확인합니다.\n3. 퀴즈를 진행하는 코드를 작성합니다."),
                    array('id' => 'work-data', 'type' => 'code', 'role' => 'work', 'code' => "quiz = [\n    {'question': '파이썬에서 화면에 출력하는 함수는?', 'answer': 'print'},\n    # 문제를 더 추가하세요.\n]\n\ndef check(user, answer):\n    # 앞뒤 공백과 대소문자를 무시하고 비교하세요.\n    return False\n"),
                    array('id' => 'check-function', 'type' => 'code', 'role' => 'check', 'locked' => true, 'code' => "# 점검: check() 함수 (결과는 참고용입니다)\nassert check('print', 'print')\nassert check('  Print ', 'print')\nassert not check('input', 'print')\nassert len(quiz) >= 3, '문제를 3개 이상 만드세요.'\nprint('점검 통과!')\n"),
                    array('id' => 'work-run', 'type' => 'code', 'role' => 'work', 'code' => "# 퀴즈를 진행하고 점수를 출력하세요.\n"),
                ),
                'solution' => array(
                    array('id' => 'solution-data', 'type' => 'code', 'role' => 'work', 'code' => "quiz = [\n    {'question': '파이썬에서 화면에 출력하는 함수는?', 'answer': 'print'},\n    {'question': '사용자 입력을 받는 함수는?', 'answer': 'input'},\n    {'question': '리스트의 길이를 구하는 함수는?', 'answer': 'len'},\n]\n\ndef check(user, answer):\n    return user.strip().lower() == answer.strip().lower()\n"),
                    array('id' => 'solution-run', 'type' => 'code', 'role' => 'work', 'code' => "correct = 0\nfor item in quiz:\n    user = input(item['question'] + ' ')\n    if check(user, item['answer']):\n        print('정답!')\n        correct += 1\n    else:\n        print('오답, 정답은', item['answer'])\n\nscore = correct / len(quiz) * 100\nprint(f'{correct}개 정답, 점수 {score:.0f}점')\n"),
                ),
            ),
            'penguin-summary-v1' => array(
                'title' => '펭귄 데이터 요약 보고서',
                'summary' => '팔머펭귄 데이터를 정리하고 그래프로 종별 특징을 설명합니다.',
                'brief' => array(
                    'description' => '추천 데이터의 팔머펭귄(penguins.csv)을 가져와 결측값을 확인하고, 종별 평균을 비교하는 표와 그래프를 만든 뒤 발견한 점을 텍스트 셀에 정리하세요.',
                    'goals' => array('pandas로 CSV를 읽고 구조를 확인한다.', '결측값을 확인하고 처리 방법을 정한다.', 'groupby와 그래프로 종별 차이를 설명한다.'),
                    'difficulty' => 'intermediate',
                    'estimatedMinutes' => 90,
                    'steps' => array(
                        array('id' => 's1', 'title' => '데이터 가져오기', 'body' => '도구 막대의 **데이터 가져오기 → 추천 데이터**에서 펭귄 데이터를 가져오세요. 읽기 코드가 새 셀에 추가됩니다.', 'hints' => array('가져온 뒤 `df.head()`와 `df.info()`로 구조를 확인합니다.')),
                        array('id' => 's2', 'title' => '결측값 처리', 'body' => '결측값이 있는 열을 찾고, 행을 지울지 다른 값으로 채울지 정한 뒤 이유를 텍스트 셀에 적으세요.', 'hints' => array('`df.isna().sum()`으로 열별 결측값 수를 셉니다.')),
                        array('id' => 's3', 'title' => '종별 비교', 'body' => '종(species)별 부리 길이·몸무게 평균을 표로 만들고 막대그래프를 그리세요.', 'hints' => array('`df.groupby(\'species\')[[...]].mean()`', '`.plot(kind=\'bar\')` 후 `plt.show()`')),
                        array('id' => 's4', 'title' => '보고서 정리', 'body' => '그래프에서 발견한 점 두 가지 이상을 근거와 함께 정리하세요.', 'hints' => array()),
                    ),
                    'checklist' => array(
                        array('id' => 'k1', 'text' => '데이터의 행·열 수와 결측값을 확인했다.', 'required' => true),
                        array('id' => 'k2', 'text' => '결측값 처리 방법과 이유를 적었다.', 'required' => true),
                        array('id' => 'k3', 'text' => '종별 평균 표와 그래프가 있다.', 'required' => true),
                        array('id' => 'k4', 'text' => '발견한 점 두 가지 이상을 근거와 함께 적었다.', 'required' => true),
                    ),
                    'links' => array(),
                ),
                'rubric' => array('mode' => 'levels', 'criteria' => array(
                    array('id' => 'r-clean', 'title' => '데이터 확인과 정제', 'levels' => array(
                        array('label' => '충분히 충족', 'points' => 30, 'description' => '구조와 결측값을 확인하고 처리 이유를 타당하게 설명한다.'),
                        array('label' => '일부 충족', 'points' => 15, 'description' => '확인은 했지만 처리 이유가 부족하다.'),
                        array('label' => '미충족', 'points' => 0, 'description' => '결측값을 확인하지 않았다.'),
                    )),
                    array('id' => 'r-analysis', 'title' => '분석과 시각화', 'levels' => array(
                        array('label' => '충분히 충족', 'points' => 40, 'description' => '종별 비교 표와 그래프가 정확하고 읽기 쉽다.'),
                        array('label' => '대체로 충족', 'points' => 25, 'description' => '표나 그래프 중 하나가 부족하다.'),
                        array('label' => '미충족', 'points' => 5, 'description' => '비교 결과가 없다.'),
                    )),
                    array('id' => 'r-report', 'title' => '해석과 보고', 'levels' => array(
                        array('label' => '충분히 충족', 'points' => 30, 'description' => '발견한 점을 그래프 근거와 함께 설명한다.'),
                        array('label' => '미충족', 'points' => 10, 'description' => '근거 없는 주장이거나 해석이 없다.'),
                    )),
                )),
                'settings' => array('maxSubmissions' => 3, 'solutionRelease' => 'never'),
                // Report-style task: checks only, no level suggestion.
                'verification' => array('mode' => 'browser', 'datasetSamples' => array('penguins'), 'setup' => '', 'checks' => self::PENGUIN_CHECKS,
                    'correctness' => array('criterionId' => '', 'thresholds' => array())),
                'starter' => array(
                    array('id' => 'guide-intro', 'type' => 'text', 'role' => 'guide', 'code' => "# 펭귄 데이터 요약 보고서\n\n**데이터 가져오기 → 추천 데이터**에서 펭귄 데이터를 먼저 가져오세요. 코드 셀과 텍스트 셀을 자유롭게 추가할 수 있습니다."),
                    array('id' => 'work-explore', 'type' => 'code', 'role' => 'work', 'code' => "# 데이터를 가져온 뒤 구조와 결측값을 확인하세요.\n"),
                    array('id' => 'work-report', 'type' => 'text', 'role' => 'work', 'code' => "## 발견한 점\n\n1. \n2. \n"),
                ),
                'solution' => array(),
            ),
        );
    }
}
