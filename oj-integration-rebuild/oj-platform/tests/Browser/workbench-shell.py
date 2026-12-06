"""Check each source overlay against its own hash-verified release on disposable loopback WordPress."""
from contextlib import ExitStack
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
import zipfile

HERE = Path(__file__).resolve().parent
AUDIT = HERE.parents[3] / '_notes/documents/plugin-audit-20261128/ui-redirect'
sys.path.insert(0, str(AUDIT / 'entry-fix'))
from verify import ROOT, cmd, judge, package

COMMON = """
oj-platform.php
src/Ui/View/WorkbenchBar.php
src/Kernel/Addon/AddonRouteHandler.php
resources/ui/css/oj-ui-system.css
resources/ui/js/oj-ui.js
modules/AdminConsole/Shell/ConsoleShell.php
modules/Groups/Presentation/GroupHtml.php
modules/Groups/Presentation/Console/GroupReportPageHandler.php
modules/Groups/Presentation/Route/GroupPageHandler.php
modules/Classes/Presentation/ClassHtml.php
modules/Classes/Presentation/Console/ClassManagementPageHandler.php
modules/Classes/Presentation/Console/ClassReportPageHandler.php
modules/Classes/Presentation/Route/ClassCatalogPageHandler.php
modules/Classes/Presentation/Route/ClassReportPageHandler.php
modules/Board/Presentation/Route/BoardPageHandler.php
modules/Board/Presentation/Console/BoardConsolePageHandler.php
""".split()

def check(kind, evidence):
    normal = kind == 'normal'
    core = ROOT / ('oj-integration-rebuild/oj-platform' if normal else 'oj-platform-judge0')
    archive = package('oj-platform', '2.13.4') if normal else package('oj-platform-judge0', '2.6.0-judge0.7')
    files = COMMON + (['src/Ui/View/PageHeaderSlots.php', 'modules/Groups/Presentation/AssessmentMatrixView.php',
                        'modules/Groups/Presentation/WorkspaceAssessmentView.php'] if normal else ['plugin-package.php'])
    def overlay(site):
        for filename in files:
            shutil.copyfile(core / filename, site / 'wp-content/plugins/oj-platform' / filename)
        if normal:
            with zipfile.ZipFile(package('oj-primm', '1.3.7')) as release:
                release.extractall(site/'wp-content/plugins')
    def verify(site, origin, cookies, php, env, temp):
        assert site.is_relative_to(temp) and origin.startswith('http://127.0.0.1:')
        if normal:
            # Real class submissions read the distinct judge database, even when no submissions exist.
            cmd(php + [str(ROOT/'_notes/documents/class-rubric-e2e/fixture.php'), 'seed'], env)
        data = json.loads(cmd(php + [str(HERE/'workbench-shell-seed.php'), kind], env))
        for role in ('teacher', 'outside'):
            cookies[role] = json.loads(cmd(php + [str(AUDIT/'F/wp.php'), 'cookie', 'fixture_'+role],env))
        try:
            subprocess.run(['node', str(HERE/'workbench-shell.cjs')], check=True, timeout=900,
                           input=json.dumps([kind, origin, data, cookies, str(evidence), str(site)]).encode())
        except subprocess.SubprocessError:
            for line in (temp/'fixture.log').read_text(encoding='utf8', errors='replace').splitlines():
                if '[OJ Platform]' in line:
                    print(line.split('[OJ Platform]')[-1].replace(env['F_PASS'], '[redacted]')[:250])
            raise
    with tempfile.TemporaryDirectory(prefix='rubric-e2e-workbar-' if normal else 'workbar-', dir=ROOT/'_notes/tmp') as td, ExitStack() as stack:
        t = Path(td)
        judge(t, dict(os.environ), stack, stack.enter_context((t/'fixture.log').open('wb')), verify, archive, overlay)

if __name__ == '__main__':
    assert __debug__ and sys.argv[1] in ('normal', 'judge0')
    evidence = Path(tempfile.mkdtemp(prefix='oj-workbar-'+sys.argv[1]+'-'))
    print('Evidence:', evidence, flush=True)
    check(sys.argv[1], evidence)
