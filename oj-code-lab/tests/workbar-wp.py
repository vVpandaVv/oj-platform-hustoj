"""Isolated two-addon workbar acceptance, source overlays on pinned releases; never package or install on a real site."""
import json,os,secrets,shutil,socket,subprocess,sys,tempfile,time,zipfile
from pathlib import Path

tests=Path(__file__).resolve().parent; root=tests.parents[1]
shared=root/'_notes/documents/plugin-audit-20261128/ui-redirect/A'
kit=root/'_notes/tmp/oj-ml-1.0-integration'; php=kit/'php83/php.exe'; db=kit/'db/mariadb-11.4.10-winx64/bin'
def port():
    with socket.socket() as s:s.bind(('127.0.0.1',0));return s.getsockname()[1]
def ready(port,proc):
    for _ in range(300):
        if proc.poll() is not None:raise SystemExit('test service failed')
        with socket.socket() as s:
            if s.connect_ex(('127.0.0.1',port))==0:return
        time.sleep(.1)
    raise SystemExit('test service timeout')

with tempfile.TemporaryDirectory(prefix='oj-ux-a-') as tmp:
    receipts=sys.argv[1:]==['--receipts']
    path=Path(tmp);site=path/'site';(path/'private').mkdir()
    shutil.copytree(kit/'wp71/wordpress',site,ignore=shutil.ignore_patterns('wp-config.php','plugins','uploads'))
    plugins=site/'wp-content/plugins';plugins.mkdir()
    packages=[('oj-platform','2.13.5'),('oj-code-lab','1.12.0-rc.9')] if receipts else [('oj-platform','2.13.2'),('oj-code-lab','1.12.0-rc.8'),('oj-ml-playgrounds','1.21.3')]
    for slug,ver in packages:
        archive=root/'_releases'/slug/ver/f'{slug}-{ver}.zip'
        import hashlib
        if hashlib.sha256(archive.read_bytes()).hexdigest()!=Path(str(archive)+'.sha256').read_text().split()[0]:raise SystemExit('invalid release checksum')
        with zipfile.ZipFile(archive) as z:
            if not all((plugins/n).resolve().is_relative_to(plugins/slug) for n in z.namelist()):raise SystemExit('invalid archive path')
            z.extractall(plugins)
        if slug!='oj-platform':
            for sub in ['src','resources/js','resources/css']:shutil.copytree(root/slug/sub,plugins/slug/sub,dirs_exist_ok=True)
            for file in [slug+'.php','plugin-package.php']:shutil.copyfile(root/slug/file,plugins/slug/file)
    shutil.copyfile(shared/'config.php',site/'wp-config.php')
    dp=port();hp=port()
    while dp==hp:hp=port()
    env=dict(os.environ,UX_SITE=str(site),UX_DB_PORT=str(dp),UX_HOST='127.0.0.1:'+str(hp),UX_PASS=secrets.token_hex(24))
    env['OCL_RECEIPTS_FIXTURE']='1' if receipts else '0'
    env.pop('UX_CLASS_LINK',None);env.pop('UX_CLASS_STAGE',None)
    null=subprocess.DEVNULL
    subprocess.run([db/'mariadb-install-db.exe','--datadir='+str(path/'db'),'--password='+env['UX_PASS'],'--port='+str(dp)],check=True,stdout=null,stderr=null)
    args=[php,'-n','-d','zend.exception_ignore_args=1','-d','display_errors=0','-d','memory_limit=512M','-d','extension_dir='+str(php.parent/'ext')]
    for ext in ['mysqli','pdo_mysql','mbstring','intl','openssl','curl','fileinfo','gd','zip']:args+=['-d','extension='+ext]
    database=subprocess.Popen([db/'mariadbd.exe','--no-defaults','--datadir='+str(path/'db'),'--bind-address=127.0.0.1','--port='+str(dp)],stdout=null,stderr=null)
    try:
        ready(dp,database)
        for script,phase in [(shared/'fixture.php','install'),(shared/'fixture.php','setup'),(tests/'workbar-wp-roles.php','activate'),(tests/'workbar-wp-roles.php','actors')]:
            run=subprocess.run(args+[script,phase],env=env,capture_output=True,timeout=240)
            if run.returncode:raise SystemExit('fixture failed: '+phase)
            print(phase,flush=True)
        auth=json.loads(run.stdout)
        server=subprocess.Popen(args+['-S',env['UX_HOST'],'-t',site,shared/'router.php'],env=env,stdout=null,stderr=null)
        try:
            ready(hp,server)
            subprocess.run(['node',tests/'workbar-live.cjs'],input=json.dumps(auth).encode(),env=env,check=True,timeout=540)
        finally:server.terminate();server.wait(30)
    finally:database.terminate();database.wait(30)
