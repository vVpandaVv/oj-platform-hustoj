"""Real WP admin-post download / multipart preview and restore. Uses only loopback and disposable DB + files."""
import contextlib
import html.parser
import json
import os
from pathlib import Path
import secrets
import shutil
import socket
import subprocess
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request

HERE = Path(__file__).resolve().parent
ROOT = HERE.parents[1]
KIT = ROOT / "_notes/tmp/oj-ml-1.0-integration"
DB = Path(os.environ.get("OJ_MARIADB_BIN", KIT / "db/mariadb-11.4.10-winx64/bin"))
PHP = Path(os.environ.get("OJ_BACKUP_PHP", KIT / "php83/php.exe"))
WP = Path(os.environ.get("OJ_WORDPRESS_ROOT", KIT / "wp71/wordpress"))


def port():
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        return sock.getsockname()[1]


@contextlib.contextmanager
def process(args, env, log, listen):
    child = subprocess.Popen(args, env=env, stdout=log, stderr=log)
    try:
        for _ in range(300):
            if child.poll() is not None:
                raise RuntimeError("Fixture service stopped")
            with socket.socket() as sock:
                if not sock.connect_ex(("127.0.0.1",listen)):
                    break
            time.sleep(.1)
        yield
    finally:
        child.terminate()
        child.wait(timeout=30)


class Forms(html.parser.HTMLParser):
    def __init__(self, content):
        super().__init__()
        self.forms, self.form = {}, None
        self.feed(content.decode())

    def handle_starttag(self, tag, attrs):
        a = dict(attrs)
        if tag == "form":
            self.form = {}
        elif self.form is not None and tag == "input" and a.get("type") == "hidden":
            self.form[a["name"]] = a.get("value","")

    def handle_endtag(self, tag):
        if tag == "form" and self.form is not None:
            self.forms[self.form.get("action")] = self.form
            self.form = None


def run():
    with tempfile.TemporaryDirectory(prefix="oj-backup-test-") as tmp:
        root = Path(tmp)
        site = root / "site"
        shutil.copytree(WP,site,ignore=shutil.ignore_patterns("wp-config.php"))
        plugs = site / "wp-content/plugins"
        ignore = shutil.ignore_patterns(".git","node_modules","tests","dist","docs","tools","output")
        for slug, src in [("oj-platform",ROOT/"oj-integration-rebuild/oj-platform"),("oj-concept-lab",ROOT/"oj-concept-lab"),("learning-materials",ROOT/"learning-materials")]:
            shutil.copytree(src,plugs/slug,ignore=ignore)
        dbp,web = port(),port()
        url = "http://127.0.0.1:"+str(web)
        secret = secrets.token_hex(24)
        env = dict(os.environ,OJ_BACKUP_TEST_SITE=str(site),OJ_BACKUP_TEST_SECRET=secret,PHP_INI_SCAN_DIR="")
        (root/"private").mkdir()
        (site/"wp-config.php").write_text("""<?php
define('DB_HOST','127.0.0.1:%d'); define('DB_NAME','oj_backup_test'); define('DB_USER','root'); define('DB_PASSWORD',getenv('OJ_BACKUP_TEST_SECRET'));
define('DB_CHARSET','utf8mb4'); define('DB_COLLATE',''); $table_prefix='wpf_';
define('WP_HOME','%s'); define('WP_SITEURL',WP_HOME); define('WP_HTTP_BLOCK_EXTERNAL',true); define('DISABLE_WP_CRON',true);
define('OJ_AI_PRIVATE_STORAGE_DIR',dirname(__DIR__).'/private');
foreach(['AUTH_KEY','SECURE_AUTH_KEY','LOGGED_IN_KEY','NONCE_KEY','AUTH_SALT','SECURE_AUTH_SALT','LOGGED_IN_SALT','NONCE_SALT'] as $key) define($key,hash_hmac('sha256',$key,getenv('OJ_BACKUP_TEST_SECRET')));
if (!defined('ABSPATH')) define('ABSPATH',__DIR__.'/'); require ABSPATH.'wp-settings.php';
""" % (dbp,url),encoding="utf-8")
        php = [str(PHP),"-n","-d","memory_limit=256M","-d","extension_dir="+str(PHP.parent/"ext")]
        for ex in ["mysqli","mbstring","openssl","curl","fileinfo","zip","intl","pdo_mysql","gd"]:
            php += ["-d","extension="+ex]
        def phase(name):
            proc=subprocess.run(php+[str(HERE/"site-fixture.php"),name],env=env,capture_output=True,timeout=150)
            if proc.returncode:
                raise RuntimeError(name+': '+(proc.stderr+proc.stdout).decode('utf-8','replace').replace(secret,'[redacted]')[-3000:])
            return proc.stdout.decode()
        with (root/"services.log").open("wb") as log:
            subprocess.run([str(DB/"mariadb-install-db.exe"),"--datadir="+str(root/"db"),"--password="+secret,"--port="+str(dbp)],stdout=log,stderr=log,check=True)
            with process([str(DB/"mariadbd.exe"),"--datadir="+str(root/"db"),"--bind-address=127.0.0.1","--port="+str(dbp),"--console"],env,log,dbp):
                subprocess.run(php+['-r',"""$db = new mysqli('127.0.0.1','root',getenv('OJ_BACKUP_TEST_SECRET'),'',(int)$argv[1]); $db->query('CREATE DATABASE oj_backup_test CHARACTER SET utf8mb4');""",str(dbp)],env=env,check=True)
                phase("install"); phase("prepare")
                admin = phase("cookie").split("COOKIES ")[1].strip()
                student_auth = phase("learner")
                student = student_auth.split("COOKIES ")[1].strip()
                student_nonce = student_auth.split("NONCE ")[1].splitlines()[0]
                def state(): return json.loads(phase("inspect").split("STATE ")[1])
                with process(php+["-S","127.0.0.1:"+str(web),"-t",str(site)],env,log,web):
                    def req(data=None, file=None, cookie=admin):
                        headers = {"Cookie":cookie}
                        path = "/oj-console/settings/migration" if data is None else "/wp-admin/admin-post.php"
                        if file is not None:
                            boundary=secrets.token_hex(24)
                            parts=[('--'+boundary+'\r\nContent-Disposition: form-data; name="'+k+'"\r\n\r\n'+v+'\r\n').encode() for k,v in data.items()]
                            parts += [('--'+boundary+'\r\nContent-Disposition: form-data; name="backup_file"; filename="fixture.ojbak"\r\nContent-Type: application/octet-stream\r\n\r\n').encode(),file,('\r\n--'+boundary+'--\r\n').encode()]
                            headers['Content-Type']='multipart/form-data; boundary='+boundary
                            body=b''.join(parts)
                        else:
                            body=None if data is None else urllib.parse.urlencode(data,doseq=True).encode()
                        request=urllib.request.Request(url+path,data=body,headers=headers)
                        try: response=urllib.request.urlopen(request,timeout=60)
                        except urllib.error.HTTPError as e: response=e
                        return response.status,response.read()
                    status, home=req()
                    forms=Forms(home).forms
                    assert status==200 and "oj_plugin_backup_download" in forms, (status,list(forms),home[:120])
                    download=forms['oj_plugin_backup_download']
                    preview=forms['oj_plugin_backup_preview']
                    ids=['oj-concept-lab','oj-platform']
                    status,archive=req(dict(download,**{'plugins[]':ids}))
                    assert status==200 and archive.startswith(b'OJDATA1\n') and b'missing-values' not in archive,(status,archive[:120])
                    assert req(dict(download,**{'plugins[]':ids,'_oj_nonce':student_nonce}),cookie=student)[0]==403
                    status,one=req(dict(download,**{'plugins[]':['oj-concept-lab']}))
                    assert status==200 and one.startswith(b'OJDATA1\n')
                    phase('edit-designs')
                    status,plan=req(preview,one)
                    assert status==200 and b'oj-platform:' not in plan and b'oj-concept-lab:posts' in plan
                    status,receipt=req(dict(Forms(plan).forms['oj_plugin_backup_restore'],approve='1'),one)
                    assert status==200 and json.loads(phase('read-designs').split('DESIGNS ')[1])==['설계 원본','설계 변경','설계 변경']
                    status,materials=req(dict(download,**{'plugins[]':['learning-materials']}))
                    assert status==200 and materials.startswith(b'OJDATA1\n')
                    phase('edit-materials')
                    status,plan=req(preview,materials)
                    assert status==200 and b'learning-materials:learning_materials' in plan
                    status,_=req(dict(Forms(plan).forms['oj_plugin_backup_restore'],approve='1'),materials)
                    assert status==200 and json.loads(phase('read-materials').split('MATERIALS ')[1])==[['원본','current-url'],['원본',None]]
                    phase('mutation')
                    status,plan=req(preview,archive)
                    assert status==200 and '백업에 없어 유지'.encode() in plan and state()==[None,'백업 후 수업',['new-value'],'after'],status
                    def approve(plan): return dict(Forms(plan).forms['oj_plugin_backup_restore'],approve='1')
                    phase('stale')
                    assert req(approve(plan),archive)[0]==422
                    assert req(preview,archive[:-1]+bytes([archive[-1]^1]))[0]==422
                    phase('collision')
                    status,plan=req(preview,archive); assert status==200
                    assert req(approve(plan),archive)[0]==422 and state()==[None,'백업 후 수업',['stale'],'after']
                    phase('uncollide')
                    status,plan=req(preview,archive); assert status==200
                    status,receipt=req(approve(plan),archive)
                    assert status==200 and '데이터 복구 완료'.encode() in receipt and state()==['보존할 수업','백업 후 수업',['missing-values'],'after'],(status,state())
                    print('PASS actual WordPress HTTP: admin checkbox export, encrypted download, multipart preview (no writes), learner denied, stale/tampered refused, multi-plugin rollback, restored DB records and preserved unrelated/new rows.')
                    if os.environ.get('OJ_BACKUP_BROWSER')=='1':
                        subprocess.run([os.environ.get('NODE_BINARY','node'),str(HERE/'browser.cjs')],env=dict(env,OJ_BACKUP_TEST_ORIGIN=url,OJ_BACKUP_TEST_COOKIE=admin),timeout=180,check=True)


if __name__=='__main__':
    run()
