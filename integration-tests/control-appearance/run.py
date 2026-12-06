"""Check actual controls from the official ZIPs in a disposable local WordPress."""
import json
import os
import secrets
import shutil
import subprocess
import sys
import tempfile
import zipfile
from contextlib import ExitStack
from pathlib import Path

HERE = Path(__file__).resolve().parent
ROOT = HERE.parents[1]
AUDIT = ROOT / '_notes/documents/plugin-audit-20261128'
OUT = ROOT / '_notes/documents/control-appearance-20261129'
REVIEW = '--review' in sys.argv
if REVIEW:
    OUT = OUT/'after'
CHANGED = {
    'oj-platform': ['modules/Groups/Presentation/AssessmentMatrixView.php','modules/Classes/Presentation/ClassAssessmentView.php',
                    'resources/features/class-problem-assessment/editor.js','resources/ui/css/oj-ui-system.css'],
    'oj-physical-computing':['resources/css/physical.css','resources/js/physical-assessment.js','resources/js/physical-assessment.bundle.js'],
    'edu-games':['resources/css/typing-evaluations.css'],
    'focus-tracker':['src/Addon/Console_Dashboard_Page_Handler.php'],
    'oj-platform-judge0':['resources/ui/css/oj-ui-system.css'],
}
sys.path.insert(0, str(AUDIT / 'followup-load'))
from run import DB, KIT, PHP, free_ports, launch, listen, run, sha


def main():
    registry = json.loads((ROOT / '_release-kit/plugins.json').read_text(encoding='utf8'))['plugins']
    latest = ROOT / '_releases/latest'
    release = {p['id']:p for p in json.loads((latest/'release-set.json').read_text(encoding='utf8'))['plugins']}
    OUT.mkdir(exist_ok=True)
    alt = '--judge0' in sys.argv
    if '--standalone' in sys.argv:
        slug='oj-platform-standalone'
        box=release[slug]
        z=latest/'packages'/box['files'][0]
        assert sha(z)==box['sha256'][0].lower()
        with tempfile.TemporaryDirectory(prefix='oj-controls-solo-',dir=ROOT/'_notes/tmp') as tmp, ExitStack() as stack:
            d=Path(tmp)
            with zipfile.ZipFile(z) as a:
                assert all(n.startswith(slug+'/') and '..' not in Path(n).parts for n in a.namelist())
                a.extractall(d)
            web=free_ports()[0]
            env=dict(os.environ,OJ_ENV='development',OJ_STORAGE_PATH=str(d/'private'),AUDIT_HTTP=str(web),CONTROL_EVIDENCE=str(OUT),CONTROL_MODE='standalone')
            php=[PHP,'-n','-dextension_dir='+str(PHP.parent/'ext'),'-dextension=pdo_sqlite','-dextension=zip','-dextension=sodium','-dextension=mbstring','-dextension=openssl']
            run(php+[d/slug/'bin/console.php','setup-token'], env, stdout=subprocess.DEVNULL)
            http=launch(stack,php+['-S','127.0.0.1:'+str(web),'-t',d/slug/'public'],env,d/'http.log')
            listen(web,http)
            run(['node',HERE/'observe.cjs'],env,input=json.dumps({'paths':[[slug,'teacher','/install']],'cookies':{'teacher':{},'student':{}},'unbound':{}}).encode(),timeout=120)
        return
    with tempfile.TemporaryDirectory(prefix='oj-ux-c-providers-', dir=ROOT/'_notes/tmp') as tmp, ExitStack() as stack:
        d = Path(tmp)
        wp = d/'wordpress'
        db, web, *_ = free_ports()
        env = dict(os.environ, AUDIT_DIR=tmp, AUDIT_DB=str(db), AUDIT_HTTP=str(web), AUDIT_PASS=secrets.token_hex(24),
                   F_EVIDENCE=tmp, CONTROL_EVIDENCE=str(OUT), CONTROL_MODE='judge0' if alt else 'review' if REVIEW else ('core' if '--core' in sys.argv else 'sample' if '--sample' in sys.argv else 'wp'))
        run(['tar.exe','-xf',KIT/'wordpress71.zip','-C',d])
        entries = []
        inventory = {}
        for p in registry:
            slug = p['id']
            z = latest/'packages'/release[slug]['files'][0]
            assert sha(z) == release[slug]['sha256'][0].lower()
            with zipfile.ZipFile(z) as a:
                files = a.namelist()
                assert not any(Path(n).is_absolute() or '..' in Path(n).parts for n in files)
                inventory[slug] = {'version':release[slug]['version'], 'css_files':sum(n.endswith('.css') for n in files),
                                   'sha256':release[slug]['sha256'][0]}
                if slug=='oj-platform-standalone' or (alt and slug!='oj-platform-judge0') or (not alt and slug=='oj-platform-judge0'):
                    continue
                a.extractall(wp/'wp-content/plugins')
                entry=next(n for n in files if n.count('/')==1 and n.endswith('/'+p['mainFile']))
                if REVIEW:
                    for name in CHANGED.get(slug, []):
                        dest=wp/'wp-content/plugins'/Path(entry).parent/name
                        assert dest.is_file()
                        shutil.copyfile(ROOT/p['source']/name,dest)
                entries.append(entry)
        (OUT/'packages.json').write_text(json.dumps(inventory, indent=2)+'\n', encoding='utf8')
        env['F_ENTRIES'] = json.dumps(entries)
        run([DB/'mariadb-install-db.exe','--datadir='+str(d/'db'),'--password='+env['AUDIT_PASS'],'--port='+str(db)],stdout=subprocess.DEVNULL)
        server = launch(stack,[DB/'mariadbd.exe','--no-defaults','--datadir='+str(d/'db'),'--bind-address=127.0.0.1','--port='+str(db),'--console'],env,d/'db.log')
        listen(db,server)
        run([DB/'mariadb.exe','--no-defaults','--host=127.0.0.1','--port='+str(db),'--user=root','--skip-ssl','--execute=CREATE DATABASE ux_c_fixture CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'],dict(env,MYSQL_PWD=env['AUDIT_PASS']))
        c = AUDIT/'ui-redirect/C'
        config = (c/'config.php').read_text(encoding='utf8').replace("define('DB_USER'", "define('OJ_AI_WEB_ROOT', __DIR__);\ndefine('OJ_AI_PRIVATE_STORAGE_DIR', dirname(__DIR__).'/private');\ndefine('DB_USER'")
        (d/'private').mkdir()
        (wp/'wp-config.php').write_text(config,encoding='utf8')
        php = [PHP,'-n','-dextension_dir='+str(PHP.parent/'ext'),'-dmemory_limit=512M','-dlog_errors=1','-ddisplay_errors=0']
        php += ['-dextension='+v for v in ['mysqli','mbstring','openssl','curl','fileinfo','zip','intl','pdo_mysql','gd']]
        def phase(file, step):
            result = subprocess.run(php+[str(file),step],env=env,capture_output=True,timeout=180)
            if result.returncode:
                raise RuntimeError(step+': '+result.stderr.decode('utf8','replace')[-1200:].replace(env['AUDIT_PASS'],'[redacted]'))
            return result.stdout
        phase(c/'seed.php','install')
        phase(ROOT/'integration-tests/class-activity-providers/site.php','activate')
        print('Activated',len(entries),'release packages',flush=True)
        if not alt:
            phase(ROOT/'integration-tests/class-activity-providers/site.php','seed')
        data = json.loads(phase(HERE/'routes.php','routes'))
        if alt and REVIEW:
            data['paths']=[p for p in data['paths'] if p[2] in {'/oj-console/problems/new','/oj-console/groups','/problems','/submissions'}]
            env['CONTROL_MODE']='judge0-review'
        if env['CONTROL_MODE']=='core':
            data['paths']=[p for p in data['paths'] if p[0] in ['oj-platform','oj-research']]
        elif env['CONTROL_MODE']=='wp':
            data['paths']=[p for p in data['paths'] if p[0] not in ['oj-platform','oj-research']]
        elif env['CONTROL_MODE']=='sample':
            from collections import defaultdict
            subsets=defaultdict(list)
            for p in data['paths']:
                if p[0] not in ['oj-platform','oj-research']:
                    subsets[tuple(p[:2])].append(p)
            data['paths']=[min(options,key=lambda p:(not any(s in p[2] for s in ('settings','evaluations','assignments','assessment')),len(p[2]))) for options in subsets.values()]
        if REVIEW and '--targets' in sys.argv:
            wanted={'/oj-console/addons/focus-tracker','/oj-addons/oj-physical-computing/lab','/oj-console/addons/oj-physical-computing/lab',
                    '/oj-console/addons/oj-physical-computing/assessments','/oj-console/addons/edu-games/typing-evaluations',
                    '/oj-console/groups/1/gradebook','/oj-console/classes/1/progress'}
            data['paths']=[p for p in data['paths'] if p[2] in wanted]
            assert {p[2] for p in data['paths']} == wanted
            env['CONTROL_MODE']='target'
        if not data['paths']:
            raise RuntimeError('No routes selected')
        if (PHP.parent/'ext/php_opcache.dll').is_file():
            php += ['-dzend_extension=opcache','-dopcache.enable_cli=1','-dopcache.memory_consumption=192','-dopcache.max_accelerated_files=16000']
        http = launch(stack,php+['-S','127.0.0.1:'+str(web),'-t',wp,HERE/'router.php'],env,d/'http.log')
        listen(web,http)
        run(['node',HERE/'observe.cjs'],env,input=json.dumps(data).encode(),timeout=1200)


if __name__=='__main__':
    main()
