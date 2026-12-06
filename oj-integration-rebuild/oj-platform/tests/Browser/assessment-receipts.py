"""Run the two teacher receipt workflows against the released baseline plus the scoped source overlay."""
from contextlib import ExitStack
import json, os, shutil, subprocess, sys, tempfile, zipfile
from pathlib import Path

HERE = Path(__file__).resolve().parent
CORE = HERE.parents[1]
ROOT = CORE.parents[1]
NOTES = ROOT/'_notes/documents'
sys.path.insert(0, str(NOTES/'plugin-audit-20261128/ui-redirect/entry-fix'))
from verify import judge, cmd, package

def overlay(site):
    for name, version in [('oj-primm','1.3.7'),('oj-essay-interview','2.9.4')]:
        with zipfile.ZipFile(package(name,version)) as addon:
            addon.extractall(site/'wp-content/plugins')
    for f in """oj-platform.php resources/ui/css/oj-ui-system.css resources/ui/js/oj-ui.js src/Ui/View/AssessmentPhases.php
    src/Ui/View/AssessmentShell.php src/Ui/View/WorkbenchBar.php src/Kernel/Addon/AddonRouteHandler.php
    modules/Problems/Presentation/Console/QuizNewPageHandler.php
    src/Kernel/Composition/ClassesComposition.php modules/Classes/Domain/LearningClass.php
    modules/Classes/Presentation/ClassHtml.php modules/Classes/Presentation/ClassAssessmentReceipts.php
    modules/Classes/Presentation/Console/ClassManagementPageHandler.php
    modules/Classes/Presentation/ClassAssessmentView.php modules/Classes/Presentation/Console/ClassReportPageHandler.php
    modules/Classes/Application/ClassProblemAssessment.php modules/Problems/Application/QuizService.php
    modules/Problems/Contract/QuizReceiptRepository.php modules/Problems/Infrastructure/WordPress/WordPressQuizRepository.php
    modules/Problems/Presentation/Console/QuizAdminListPageHandler.php modules/Problems/Presentation/Console/QuizAssessmentReceipts.php
    modules/Problems/Presentation/Console/QuizAdminStatisticsPageHandler.php modules/Problems/Presentation/Console/QuizEditPageHandler.php""".split():
        shutil.copyfile(CORE/f,site/'wp-content/plugins/oj-platform'/f)

def verify(site, origin, cookies, php, env, temp):
    assert site.is_relative_to(temp) and origin.startswith('http://127.0.0.1:')
    print('Isolated WordPress ready; activating verified PRIMM 1.3.7 and Essay 2.9.4.',flush=True)
    cmd(php+[str(HERE/'assessment-receipts-seed.php'),'activate'],env)
    seed = json.loads(cmd(php+[str(NOTES/'class-rubric-e2e/fixture.php'),'seed'],env))
    assert f"Version: {seed['core']}\n" in (CORE/'oj-platform.php').read_text(encoding='utf8')
    seed['quiz'] = json.loads(cmd(php+[str(HERE/'assessment-receipts-seed.php')],env))
    seed.update(origin=origin,site=str(site),php=php)
    print('Synthetic assessments ready; running Chrome.',flush=True)
    p = subprocess.run(['node',str(HERE/'assessment-receipts.cjs')],input=json.dumps(seed).encode(),env=env,timeout=700)
    if p.returncode:
        for line in (temp/'fixture.log').read_text(encoding='utf8',errors='replace').splitlines():
            if '[OJ Platform]' in line or 'WordPress database error' in line:
                print(line.replace(env['F_PASS'],'[redacted]')[:320])
        raise RuntimeError('Browser assertions failed')

if __name__ == '__main__':
    assert __debug__
    with tempfile.TemporaryDirectory(prefix='rubric-e2e-receipts-',dir=ROOT/'_notes/tmp') as td, ExitStack() as stack:
        t=Path(td)
        judge(t,dict(os.environ),stack,stack.enter_context((t/'fixture.log').open('wb')),verify,package('oj-platform','2.13.5'),overlay)
