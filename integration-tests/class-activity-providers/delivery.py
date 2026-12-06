"""Use only installed release ZIPs and a disposable loopback DB. Never use wp-config from an existing site."""
from contextlib import ExitStack
import json, os, re, secrets, shutil, subprocess, sys, tempfile, zipfile
from pathlib import Path
HERE=Path(__file__).resolve().parent
ROOT=HERE.parents[1]
AUDIT=ROOT/'_notes/documents/plugin-audit-20261128'
BASE=AUDIT/'class-providers'
CANDIDATE='--candidate' in sys.argv
OUT=BASE/('candidate' if CANDIDATE else 'baseline')
C=AUDIT/'ui-redirect/C'
sys.path.insert(0,str(AUDIT/'followup-load'))
from run import KIT,DB,PHP,free_ports,launch,listen,sha,run

def main():
    OUT.mkdir(exist_ok=True)
    with tempfile.TemporaryDirectory(prefix='oj-ux-c-providers-',dir=ROOT/'_notes/tmp') as temp, ExitStack() as stack:
        d=Path(temp); wp=d/'wordpress'; db,web,*_=free_ports()
        env=dict(os.environ,AUDIT_DIR=temp,AUDIT_DB=str(db),AUDIT_HTTP=str(web),AUDIT_PASS=secrets.token_hex(24),F_EVIDENCE=str(OUT))
        run(['tar.exe','-xf',KIT/'wordpress71.zip','-C',temp])
        pkgs={}; entries=[]
        pinned=json.loads((BASE/'packages.json').read_text(encoding='utf8'))
        registry=json.loads((ROOT/'_release-kit/plugins.json').read_text(encoding='utf8'))
        for x in registry['plugins']:
            slug=x['id']
            if slug in ['oj-platform-standalone','oj-platform-judge0','oj-research']: continue
            filename=pinned[slug]['file']
            version=filename.removeprefix(slug+'-').removesuffix('.zip')
            assert re.fullmatch(r'\d+\.\d+\.\d+(?:-rc\.\d+)?',version)
            z=ROOT/'_releases'/slug/version/filename; h=sha(z)
            if CANDIDATE and slug=='oj-platform':
                z=ROOT/'_releases/oj-platform/2.13.2/oj-platform-2.13.2.zip'; h=sha(z)
            else: assert h==pinned[slug]['sha256']
            assert h==Path(str(z)+'.sha256').read_text().split()[0].lower()
            with zipfile.ZipFile(z) as a:
                assert all(n.startswith(slug+'/') and '..' not in Path(n).parts for n in a.namelist())
            pkgs[slug]=dict(file=z.name,sha256=h)
            entries.append(slug+'/'+x['mainFile'])
            run(['tar.exe','-xf',z,'-C',wp/'wp-content/plugins'])
        assert len(pkgs)==17
        (OUT/'packages.json').write_text(json.dumps(pkgs,indent=2)+'\n',encoding='utf8')
        env['F_ENTRIES']=json.dumps(entries)
        run([DB/'mariadb-install-db.exe','--datadir='+str(d/'db'),'--password='+env['AUDIT_PASS'],'--port='+str(db)],stdout=subprocess.DEVNULL)
        mysqld=launch(stack,[DB/'mariadbd.exe','--no-defaults','--datadir='+str(d/'db'),'--bind-address=127.0.0.1','--port='+str(db),'--console'],env,d/'db.log')
        listen(db,mysqld)
        run([DB/'mariadb.exe','--no-defaults','--host=127.0.0.1','--port='+str(db),'--user=root','--skip-ssl','--execute=CREATE DATABASE ux_c_fixture CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'],dict(env,MYSQL_PWD=env['AUDIT_PASS']))
        config=(C/'config.php').read_text(encoding='utf8').replace("define('DB_USER'", "define('OJ_AI_WEB_ROOT', __DIR__);\ndefine('OJ_AI_PRIVATE_STORAGE_DIR', dirname(__DIR__).'/private');\ndefine('DB_USER'")
        (d/'private').mkdir()
        (wp/'wp-config.php').write_text(config,encoding='utf8')
        php=[PHP,'-n','-dextension_dir='+str(PHP.parent/'ext'),'-dmemory_limit=512M','-dlog_errors=1','-ddisplay_errors=0']
        php+=['-dextension='+v for v in ['mysqli','mbstring','openssl','curl','fileinfo','zip','intl','pdo_mysql','gd']]
        def phase(file,p):
            res=subprocess.run(php+[str(file),p],env=env,capture_output=True,timeout=240)
            if res.returncode: raise RuntimeError(p+': '+(res.stderr+res.stdout).decode('utf8','replace').replace(env['AUDIT_PASS'],'[redacted]')[-1450:])
            return res.stdout.decode('utf8')
        phase(C/'seed.php','install')
        phase(C/'seed.php','core')
        phase(HERE/'site.php','activate')
        phase(HERE/'site.php','arena-before')
        if CANDIDATE:
            plugin=wp/'wp-content/plugins/oj-code-arena'
            files=['src/Addon/Game_Workspace.php','plugin-package.php','oj-code-arena.php']
            overlay={}
            for name in files:
                src=ROOT/'oj-code-arena'/name
                shutil.copyfile(src,plugin/name)
                overlay[name]=sha(plugin/name)
            (OUT/'arena-overlay.json').write_text(json.dumps(overlay,indent=2)+'\n',encoding='utf8')
            phase(HERE/'site.php','arena-after')
        creds=json.loads(phase(HERE/'site.php','seed'))
        http=launch(stack,php+['-S','127.0.0.1:'+str(web),'-t',wp,C/'router.php'],env,d/'http.log')
        listen(web,http)
        run(['node',HERE/'observe.cjs'],env,input=json.dumps(creds).encode(),timeout=480)
if __name__=='__main__': main()
