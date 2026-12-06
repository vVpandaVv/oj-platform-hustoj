"""Run existing offline provider fixtures; compare their first-party PHP against the actual delivery."""
from pathlib import Path
import hashlib,json,os,subprocess,tempfile,zipfile
ROOT=Path(__file__).resolve().parents[2]
OUT=ROOT/'_notes/documents/plugin-audit-20261128/class-providers'
pkg=json.loads((OUT/'packages.json').read_text(encoding='utf8'))
reg=json.loads((ROOT/'_release-kit/plugins.json').read_text(encoding='utf8'))
src={x['id']:ROOT/x['source'] for x in reg['plugins']}
comparison={}
for slug,info in pkg.items():
    matched=0;diff=[]
    version=info['file'].removeprefix(slug+'-').removesuffix('.zip')
    with zipfile.ZipFile(ROOT/'_releases'/slug/version/info['file']) as z:
        for name in z.namelist():
            rel=name.split('/',1)[1]
            if not rel.endswith('.php') or '/vendor/' in '/'+rel: continue
            f=src[slug]/rel
            if f.is_file() and hashlib.sha256(f.read_bytes()).digest()==hashlib.sha256(z.read(name)).digest():matched+=1
            else: diff.append(rel)
    comparison[slug]={'identical_php':matched,'different_php':diff}
checks=['integration-tests/learning-workspace/providers.php','integration-tests/learning-workspace/shared-practice-templates.php',
    'oj-essay-interview/tests/workspace-providers.php','edu-games/tests/learning-workspace.php','oj-code-arena/tests/php/assessment-workspace.php',
    'oj-ml-playgrounds/tests/learning-workspace-regression.php','oj-physical-computing/tests/workspace-gradebook.php','oj-code-lab/tests/projects.php',
    'integration-tests/learning-workspace/class-block-form.cjs','integration-tests/learning-workspace/addon-teacher-status-browser.cjs',
    'integration-tests/learning-workspace/ml-deployment-browser.cjs']
env=dict(os.environ,PHP_BINARY='D:/php/php.exe',PHP_EXTENSION_DIR='D:/php/ext',PLAYWRIGHT_EXECUTABLE_PATH='C:/Program Files/Google/Chrome/Application/chrome.exe')
env.update(OJ_PHP=env['PHP_BINARY'],OJ_CHROME=env['PLAYWRIGHT_EXECUTABLE_PATH'])
results={}
for file in checks:
    args=['D:/php/php.exe','-dextension=pdo_sqlite','-dextension=openssl','-dextension=zip'] if file.endswith('.php') else ['node']
    try:
        with tempfile.TemporaryDirectory() as ini:
            extra=[str(OUT/'class-block-regression')] if file.endswith('class-block-form.cjs') else []
            child=dict(env)
            if file.endswith('addon-teacher-status-browser.cjs'):
                (Path(ini)/'sqlite.ini').write_text('extension=pdo_sqlite\n',encoding='ascii')
                child['PHP_INI_SCAN_DIR']=ini
            p=subprocess.run(args+[file]+extra,env=child,cwd=ROOT,timeout=180,capture_output=True)
        msg=(p.stdout+p.stderr).decode('utf8','replace')
        results[file]={'code':p.returncode,'output':msg[:600]+'\n...\n'+msg[-400:] if len(msg)>1024 else msg}
    except subprocess.TimeoutExpired:results[file]={'code':None,'output':'Timed out after 150s'}
    print(file,results[file]['code'],flush=True)
    (OUT/'regressions.json').write_text(json.dumps({'working_source_vs_zip':comparison,'tests':results},indent=2,ensure_ascii=False)+'\n',encoding='utf8')
if any(result['code']!=0 for result in results.values()):
    raise SystemExit('Existing regression failure; see regressions.json')
