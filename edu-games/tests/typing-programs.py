"""Execute curated typing programs; fixtures never alter production I/O metadata."""
from pathlib import Path
import argparse, hashlib, json, os, shutil, subprocess, sys, tempfile

ROOT = Path(__file__).resolve().parents[1]
WORKSPACE = ROOT.parent

def interactive_cases():
    cases = {}
    def add(sample, stdin, stdout, basis):
        cases.setdefault(sample, []).append(dict(stdin=stdin, stdout=stdout, basis=basis))
    for budget in [4999, 5000, 6000]:
        difference = 'Need: 1' if budget == 4999 else 'Change: ' + str(budget - 5000)
        add('py-beginner-shopping', str(budget)+'\n', 'Budget: Items: 5\nTotal: 5000\n'+difference+'\nDiscount: 500\nPayment: 4500\n', 'Five prices total 5000; test below/equal/above budget and the 5000 discount boundary.')
    for name in ['1반', '']:
        add('py-beginner-scores', name+'\n', 'Class: Class: '+name+'\nStudents: 6\nAverage: 79.66666666666667\nPassed: 3\nHighest: 91\nKeep learning\n', 'Six scores total 478; three pass 80; highest 91. Include an empty class label.')
    days = 'Day 1 4200\nDay 2 6100\nDay 3 5300\nDay 4 7800\nDay 5 4900\nDay 6 8200\nDay 7 6500\n'
    for goal, success in [(6000, 4), (5300, 5), (8201, 0), (0, 7)]:
        ending = 'Weekly goal reached' if success >= 5 else 'Try again next week'
        add('py-beginner-walking', str(goal)+'\n', 'Daily goal: '+days+'Total: 43000\nAverage: 6142.857142857143\nSuccessful days: '+str(success)+'\nOther days: '+str(7-success)+'\n'+ending+'\n', 'Fixed week totals 43000; exact five-day boundary and zero/all successful days.')
    for capacity in [20, 26, 0]:
        output = 'Seats: '
        for stop, count in enumerate([5, 13, 16, 22, 26], 1):
            seats = 'Standing: '+str(count-capacity) if count > capacity else 'Empty seats: '+str(capacity-count)
            output += 'Stop: '+str(stop)+'\nPassengers: '+str(count)+'\n'+seats+'\n'
        add('py-beginner-bus', str(capacity)+'\n', output+'Final passengers: 26\nFare: 1200\nIncome: 31200\n', 'Independent cumulative arrivals 5/13/16/22/26; exact final capacity and no seats.')
    c_examples = {
        'c-beginner-scores': (478, 91, [(80, 3), (91, 1), (92, 0)]),
        'c-beginner-walking': (43000, 8200, [(6000, 4), (6500, 3), (6501, 2)]),
        'c-beginner-stock': (50, 15, [(10, 2), (9, 3), (16, 0)]),
        'c-beginner-temperature': (172, 29, [(25, 3), (27, 2), (30, 0)]),
    }
    for sample, (total, highest, goals) in c_examples.items():
        for goal, passed in goals:
            end = 'Goal reached' if passed >= 3 else 'Try again'
            add(sample, str(goal)+'\n', f'Goal: Total: {total}\nPassed: {passed}\nHighest: {highest}\n{end}\n', 'Totals/highest independently checked from the stated fixed arrays; three-pass boundary and an unattainable goal.')
    return cases

def run_programs(report_file):
    php = os.environ.get('PHP_BINARY', 'D:/php/php.exe')
    raw = subprocess.run([php, 'tests/bridge.php', 'rules'], cwd=ROOT, capture_output=True, text=True, encoding='utf-8', timeout=30)
    raw.check_returncode()
    samples = json.loads(raw.stdout)['code-typing']['rules']['samples']
    reference = json.loads((ROOT/'src/Games/Modules/Code_Typing/expected-output.json').read_text(encoding='utf-8'))
    inputs = interactive_cases()
    assert len(reference) == 70
    programs = [item for item in samples if item['mode'] != 'keyword']
    assert set(item['id'] for item in programs) == set(reference) | set(inputs)
    compiler = shutil.which(os.environ.get('CC', 'gcc'))
    if compiler is None:
        raise RuntimeError('A C17 compiler is required for this execution suite; no reference is silently skipped.')
    environment = dict(os.environ, PYTHONIOENCODING='utf-8')
    temporary_root = (WORKSPACE/'_notes/tmp/assessment-quality-cleanup-20261204').resolve()
    temporary_root.mkdir(parents=True, exist_ok=True)
    directory = Path(tempfile.mkdtemp(prefix='typing-programs-', dir=temporary_root))
    results = []
    try:
        for sample in programs:
            identifier = sample['id']; source = sample['content']
            sha = hashlib.sha256(source.encode('utf-8')).hexdigest()
            cases = inputs.get(identifier)
            if identifier in reference:
                assert sha == reference[identifier]['sha256'], identifier+' reference hash'
                cases = [dict(stdin='', stdout=reference[identifier]['stdout'], basis='Existing checked-in output reference; its content SHA is unchanged.')]
            folder = directory/identifier; folder.mkdir()
            warnings = ''
            if sample['language'] == 'python':
                program = folder/'program.py'; program.write_text(source, encoding='utf-8')
                command = [sys.executable, '-I', str(program)]
            else:
                assert sample['language'] == 'c', identifier+' language'
                (folder/'program.c').write_text(source, encoding='utf-8')
                compiled = subprocess.run([compiler, '-std=c17', '-Wall', '-Wextra', 'program.c', '-o', 'program.exe'], cwd=folder, capture_output=True, text=True, encoding='utf-8', errors='replace', timeout=30)
                assert compiled.returncode == 0, identifier+' compile: '+compiled.stderr
                warnings = compiled.stderr
                command = [str(folder/'program.exe')]
            actual_cases = []
            for case in cases:
                executed = subprocess.run(command, cwd=folder, input=case['stdin'], capture_output=True, text=True, encoding='utf-8', env=environment, timeout=3)
                actual = executed.stdout.replace('\r\n','\n'); expected = case['stdout'].replace('\r\n','\n')
                assert executed.returncode == 0 and not executed.stderr, identifier+' runtime: '+executed.stderr
                assert actual == expected, identifier+' output differs: '+repr((case['stdin'],actual,expected))
                actual_cases.append(dict(**case, passed=True))
            results.append(dict(id=identifier, language=sample['language'], sourceSha256=sha, origin='existing-no-input-reference' if identifier in reference else 'test-only-explicit-input', compilerWarnings=warnings, cases=actual_cases))
    finally:
        resolved = directory.resolve()
        assert resolved.parent == temporary_root and resolved.name.startswith('typing-programs-')
        shutil.rmtree(resolved)
    data = dict(passed=True, python=sys.version, compiler=compiler, compilerVersion=subprocess.run([compiler,'--version'],capture_output=True,text=True,encoding='utf-8').stdout.splitlines()[0], programs=len(results), existingNoInputPrograms=70, interactivePrograms=8, cases=sum(len(row['cases']) for row in results), keywordLists=sum(item['mode']=='keyword' for item in samples), compilerWarnings=[dict(id=row['id'],warning=row['compilerWarnings']) for row in results if row['compilerWarnings']], results=results)
    if report_file:
        report_file.parent.mkdir(parents=True, exist_ok=True); report_file.write_text(json.dumps(data,ensure_ascii=False,indent=2)+'\n',encoding='utf-8')
    print(json.dumps({key:value for key,value in data.items() if key!='results'},ensure_ascii=False))
    return 1 if data['compilerWarnings'] else 0

if __name__ == '__main__':
    parser=argparse.ArgumentParser();parser.add_argument('--report',type=Path);args=parser.parse_args()
    raise SystemExit(run_programs(args.report))
