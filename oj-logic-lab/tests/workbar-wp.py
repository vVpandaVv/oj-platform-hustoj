"""Three real role-gated WordPress lab pages, on a disposable loopback installation."""
from contextlib import ExitStack
from pathlib import Path
import json, os, secrets, shutil, subprocess, sys, tempfile

HERE=Path(__file__).resolve().parent
ROOT=HERE.parents[1]
AUDIT=ROOT/'_notes/documents/plugin-audit-20261128'
C=AUDIT/'ui-redirect/C'
sys.path.insert(0,str(AUDIT/'followup-load'))
from run import KIT,DB,PHP,free_ports,launch,listen,run,sha

def main():
    evidence=ROOT/'_notes/tmp/three-lab-workbars/core-2.13.4';evidence.mkdir(parents=True,exist_ok=True)
    with tempfile.TemporaryDirectory(prefix='oj-ux-c-workbars-',dir=ROOT/'_notes/tmp') as folder, ExitStack() as stack:
        d=Path(folder);wp=d/'wordpress';db,web,*_=free_ports()
        env=dict(os.environ,AUDIT_DIR=folder,AUDIT_DB=str(db),AUDIT_HTTP=str(web),AUDIT_PASS=secrets.token_hex(24),BAR_EVIDENCE=str(evidence))
        run(['tar.exe','-xf',KIT/'wordpress71.zip','-C',d])
        plugins=wp/'wp-content/plugins'
        core=ROOT/'_releases/oj-platform/2.13.4/oj-platform-2.13.4.zip'
        assert sha(core)==Path(str(core)+'.sha256').read_text().split()[0].lower()
        run(['tar.exe','-xf',core,'-C',plugins])
        for slug in ['oj-logic-lab','oj-os-lab','oj-network-lab']:
            shutil.copytree(ROOT/slug,plugins/slug,ignore=shutil.ignore_patterns('tests','docs','tools','scripts','node_modules','.git'))
        run([DB/'mariadb-install-db.exe','--datadir='+str(d/'db'),'--password='+env['AUDIT_PASS'],'--port='+str(db)],stdout=subprocess.DEVNULL)
        proc=launch(stack,[DB/'mariadbd.exe','--no-defaults','--datadir='+str(d/'db'),'--bind-address=127.0.0.1','--port='+str(db),'--console'],env,d/'db.log')
        listen(db,proc)
        run([DB/'mariadb.exe','--no-defaults','--host=127.0.0.1','--port='+str(db),'--user=root','--skip-ssl','--execute=CREATE DATABASE ux_c_fixture CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'],dict(env,MYSQL_PWD=env['AUDIT_PASS']))
        shutil.copyfile(C/'config.php',wp/'wp-config.php')
        php=[PHP,'-n','-dextension_dir='+str(PHP.parent/'ext'),'-dmemory_limit=512M','-ddisplay_errors=0','-dlog_errors=1']
        php+=['-dextension='+x for x in ['mysqli','mbstring','openssl','curl','fileinfo','zip','intl']]
        for file,phase in [(C/'seed.php','install'),(C/'seed.php','core'),(HERE/'workbar-actors.php','activate')]:
            print('Fixture:',phase,flush=True);run(php+[file,phase],env,stdout=subprocess.DEVNULL)
        actors=run(php+[HERE/'workbar-actors.php','roles'],env,stdout=subprocess.PIPE).stdout
        json.loads(actors)
        server=launch(stack,php+['-S','127.0.0.1:'+str(web),'-t',wp,C/'router.php'],env,d/'web.log');listen(web,server)
        run(['node',HERE/'workbar-roles.cjs'],env,input=actors,timeout=900)

if __name__=='__main__':main()
