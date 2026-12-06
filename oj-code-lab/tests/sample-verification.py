#!/usr/bin/env python3
"""Runs the bundled sample templates' execution checks (src/Projects/Sample_Projects.php)
under CPython the way resources/js/project-verify.js runs them in Pyodide: setup, the
learner's code cells, then the checks with expect() in one shared namespace. Each
learner variant must land on the intended rubric level."""
import builtins, contextlib, io, json, random, subprocess, sys
from pathlib import Path
sys.stdout.reconfigure(encoding='utf-8')
ROOT = Path(__file__).resolve().parents[1]
PHP = sys.argv[1] if len(sys.argv) > 1 else 'php'
CODE = r'require $argv[1]; echo json_encode(OjCodeLab\Projects\Sample_Projects::definitions(), JSON_UNESCAPED_UNICODE);'
DEFS = json.loads(subprocess.run([PHP, '-r', CODE, str(ROOT / 'src/Projects/Sample_Projects.php')], capture_output=True, text=True, encoding='utf-8', check=True).stdout)
REAL = (builtins.input, builtins.print, random.randint)

def run(setup, cells, checks):
    builtins.input, builtins.print, random.randint = REAL
    def eof(prompt=''): raise EOFError('EOF when reading a line')
    builtins.input = eof   # verify page answers input() with end-of-input
    g = {'__name__': '__main__'}
    tests = []; errors = []
    out = io.StringIO()
    with contextlib.redirect_stdout(out):
        for label, code in [('setup', setup)] + [('cell', c) for c in cells]:
            if not code: continue
            try: exec(compile(code, '<' + label + '>', 'exec'), g)
            except BaseException as e: errors.append(label + ': ' + type(e).__name__ + ': ' + str(e))
        marker = builtins.print  # like project-verify.js: results go through print() after the learner code
        def expect(name, condition, points=1, message=''):
            try:
                ok = bool(condition() if callable(condition) else condition); msg = message
            except Exception as e:
                ok = False; msg = str(message) + ' ' + type(e).__name__ + ': ' + str(e)
            tests.append((name, ok, points, msg))
            marker('' + json.dumps({'name': name, 'passed': ok, 'points': points}, ensure_ascii=False), flush=True)
            return ok
        g['expect'] = expect
        try: exec(compile(checks, '<검증 코드>', 'exec'), g)
        except Exception as e: errors.append('checks: ' + type(e).__name__ + ': ' + str(e))
    builtins.input, builtins.print, random.randint = REAL
    total = sum(t[2] for t in tests); got = sum(t[2] for t in tests if t[1])
    return round(got / total * 100, 1) if total else None, tests, errors

failures = 0
def level(config, rate):
    for index, minimum in enumerate(config['correctness']['thresholds']):
        if rate >= minimum:
            return index
    return len(config['correctness']['thresholds']) - 1

def case(key, name, cells, expected_rate, expected_level=None):
    global failures
    config = DEFS[key]['verification']
    rate, tests, errors = run(config.get('setup', ''), cells, config['checks'])
    got = level(config, rate) if config['correctness']['thresholds'] else None
    ok = rate == expected_rate and got == expected_level
    failures += 0 if ok else 1
    print(('PASS ' if ok else 'FAIL ') + key + ' / ' + name + ': rate=' + str(rate) + ' level=' + str(got)
          + ('' if ok else ' tests=' + repr([(t[0], t[1]) for t in tests]) + ' errors=' + repr(errors)))

GUESS = {
 'endless': ["import random\nanswer = random.randint(1, 100)\nwhile True:\n    g = int(input())\n    print('down' if g > answer else 'up')\n"],
 'solution': ["import random\n\nanswer = random.randint(1, 100)\ntries = 0\n\nwhile True:\n    text = input('1~100 사이의 수: ')\n    if not text.isdigit():\n        print('숫자를 입력하세요.')\n        continue\n    guess = int(text)\n    tries += 1\n    if guess < answer:\n        print('더 큰 수입니다.')\n    elif guess > answer:\n        print('더 작은 수입니다.')\n    else:\n        print(f'정답! {tries}번 만에 맞혔습니다.')\n        break\n"],
 'starter': ["import random\n\nanswer = random.randint(1, 100)\ntries = 0\n\n# 여기에 정답을 맞힐 때까지 반복하는 코드를 작성하세요.\n"],
 'one-compare': ["import random\nanswer = random.randint(1, 100)\nguess = int(input())\nif guess < answer:\n    print('UP')\nelif guess > answer:\n    print('DOWN')\nelse:\n    print('정답')\n"],
 'no-count': ["import random\nanswer = random.randint(1, 100)\nwhile True:\n    g = int(input('수: '))\n    if g > answer: print('너무 커요')\n    elif g < answer: print('너무 작아요')\n    else:\n        print('맞았어요!')\n        break\n"],
 'no-break': ["import random\nanswer = random.randint(1, 100)\ntries = 0\nwhile True:\n    g = int(input())\n    tries += 1\n    if g > answer: print('down')\n    elif g < answer: print('up')\n    else: print('정답', tries)\n"],
 'from-import': ["from random import randint\nanswer = randint(1, 100)\ncount = 0\nwhile True:\n    print('수를 입력하세요')\n    g = int(input())\n    count += 1\n    if g == answer:\n        print('정답!', count, '번')\n        break\n    print('더 작게' if g > answer else '더 크게')\n"],
}

LOCK="# 점검: check() 함수 (결과는 참고용입니다)\nassert check('print', 'print')\nassert check('  Print ', 'print')\nassert not check('input', 'print')\nassert len(quiz) >= 3, '문제를 3개 이상 만드세요.'\nprint('점검 통과!')\n"
DATA="quiz = [\n    {'question': '파이썬에서 화면에 출력하는 함수는?', 'answer': 'print'},\n    {'question': '사용자 입력을 받는 함수는?', 'answer': 'input'},\n    {'question': '리스트의 길이를 구하는 함수는?', 'answer': 'len'},\n]\n\ndef check(user, answer):\n    return user.strip().lower() == answer.strip().lower()\n"
RUN="correct = 0\nfor item in quiz:\n    user = input(item['question'] + ' ')\n    if check(user, item['answer']):\n        print('정답!')\n        correct += 1\n    else:\n        print('오답, 정답은', item['answer'])\n\nscore = correct / len(quiz) * 100\nprint(f'{correct}개 정답, 점수 {score:.0f}점')\n"
QUIZ = {
 'solution':[DATA,LOCK,RUN],
 'starter':["quiz = [\n    {'question': '파이썬에서 화면에 출력하는 함수는?', 'answer': 'print'},\n    # 문제를 더 추가하세요.\n]\n\ndef check(user, answer):\n    # 앞뒤 공백과 대소문자를 무시하고 비교하세요.\n    return False\n",LOCK,"# 퀴즈를 진행하고 점수를 출력하세요.\n"],
 'no-lower':[DATA.replace('.strip().lower()','.strip()'),LOCK,RUN],
 'print-then-input':[DATA,LOCK,"right=0\nfor q in quiz:\n    print(q['question'])\n    a=input('답: ')\n    if check(a,q['answer']): right+=1\nprint('맞힌 개수:', right)\nprint('점수:', round(right/len(quiz)*100, 1))\n"],
 'no-score':[DATA,LOCK,"for q in quiz:\n    a=input(q['question'])\n    print('O' if check(a,q['answer']) else 'X')\n"],
 'four-questions':[DATA.replace("]\n\ndef","    {'question': '정수로 바꾸는 함수는?', 'answer': 'int'},\n]\n\ndef"),LOCK,RUN],
}

PENGUINS = str(ROOT / 'resources/sample-datasets/penguins.csv')
R = 'import pandas as pd\ndf = pd.read_csv(' + repr(PENGUINS) + ')\ndf.head()\n'
PENGUIN = {
 'full':[R,"df = df.dropna(subset=['bill_length_mm','body_mass_g'])\n","summary = df.groupby('species')[['bill_length_mm','body_mass_g']].mean()\nsummary\n"],
 'fill':[R,"clean = df.fillna(df.mean(numeric_only=True))\n","means = clean.groupby('species')['body_mass_g'].mean()\n"],
 'read-only':[R,"df.isna().sum()\n"],
 'no-store':[R,"df = df.dropna()\n","df.groupby('species').mean(numeric_only=True)\n"],
 'nothing':["# 데이터를 가져온 뒤 구조와 결측값을 확인하세요.\n"],
}

# number guess: r-run levels 충분/대체로/일부/미충족
for name, rate, lv in [('solution', 100.0, 0), ('from-import', 100.0, 0), ('no-count', 83.3, 1), ('no-break', 66.7, 1), ('one-compare', 33.3, 2), ('endless', 50.0, 2), ('starter', 16.7, 3)]:
    case('number-guess-v1', name, GUESS[name], rate, lv)
# quiz: r-logic levels 충분/대체로/미충족
for name, rate, lv in [('solution', 100.0, 0), ('print-then-input', 100.0, 0), ('four-questions', 100.0, 0), ('no-score', 66.7, 1), ('no-lower', 50.0, 1), ('starter', 16.7, 2)]:
    case('quiz-app-v1', name, QUIZ[name], rate, lv)
# penguin: checks only, no level
for name, rate in [('full', 100.0), ('fill', 100.0), ('no-store', 50.0), ('read-only', 25.0), ('nothing', 0.0)]:
    case('penguin-summary-v1', name, PENGUIN[name], rate)
# the starter and solution cells shipped with the samples
for key in ('number-guess-v1', 'quiz-app-v1'):
    for part, rate in (('solution', 100.0), ('starter', 16.7)):
        cells = [c['code'] for c in DEFS[key][part] if c['type'] == 'code']
        if part == 'solution' and key == 'quiz-app-v1':
            cells.insert(1, [c['code'] for c in DEFS[key]['starter'] if c.get('role') == 'check'][0])
        case(key, 'shipped ' + part, cells, rate, 0 if part == 'solution' else len(DEFS[key]['verification']['correctness']['thresholds']) - 1)
print('failures:', failures)
sys.exit(1 if failures else 0)
