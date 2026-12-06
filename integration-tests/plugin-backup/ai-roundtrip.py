"""Optional AI Dashboard case, using the common fixture's CLI setup, services and form parser."""
import http.client
import json
import os
import re
import secrets
import shutil
import subprocess
import tempfile
import urllib.parse
from pathlib import Path

from roundtrip import DB, PHP, WP, HERE, ROOT, Forms, port, process


def post(port_no, cookie, fields=None, archive=None):
    headers = {"Cookie": cookie}
    path = "/oj-console/settings/migration" if fields is None else "/wp-admin/admin-post.php"
    body = None
    if archive is not None:
        boundary = secrets.token_hex(24)
        chunks = [f'--{boundary}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'.encode()
                  for k, v in fields.items()]
        chunks += [f'--{boundary}\r\nContent-Disposition: form-data; name="backup_file"; filename="ai.ojbak"\r\n'
                   'Content-Type: application/octet-stream\r\n\r\n'.encode(), archive, f'\r\n--{boundary}--\r\n'.encode()]
        body = b''.join(chunks)
        headers["Content-Type"] = "multipart/form-data; boundary=" + boundary
    elif fields is not None:
        body = urllib.parse.urlencode(fields).encode()
        headers["Content-Type"] = "application/x-www-form-urlencoded"
    conn = http.client.HTTPConnection("127.0.0.1", port_no, timeout=60)
    try:
        conn.request("GET" if fields is None else "POST", path, body, headers)
        resp = conn.getresponse()
        return resp.status, resp.read()
    finally:
        conn.close()


def run():
    with tempfile.TemporaryDirectory(prefix="oj-backup-test-ai-") as tmp:
        base = Path(tmp)
        site = base / "site"
        private = base / "private"
        private.mkdir()
        print("Preparing disposable WordPress and plugin sources", flush=True)
        shutil.copytree(WP, site, ignore=shutil.ignore_patterns("wp-config.php", "mu-plugins"))
        ignore = shutil.ignore_patterns(".git", "node_modules", "tests", "_notes", ".cache", ".phpunit.cache",
                                        "dist", "docs", "tools", "output", "tmp", "build", "plate", "vendor-bin")
        for slug in ["oj-platform", "oj-concept-lab", "learning-materials", "oj-ai-dashboard"]:
            source = ROOT / ("oj-integration-rebuild" if slug == "oj-platform" else "") / slug
            shutil.copytree(source, site / "wp-content/plugins" / slug, ignore=ignore)
        dbp, web = port(), port()
        while web == dbp:
            web = port()
        secret = secrets.token_hex(24)
        env = dict(os.environ, OJ_BACKUP_TEST_SITE=str(site), OJ_BACKUP_TEST_SECRET=secret, PHP_INI_SCAN_DIR="")
        (site / "wp-config.php").write_text("""<?php
define('DB_HOST','127.0.0.1:%d'); define('DB_NAME','oj_backup_test'); define('DB_USER','root'); define('DB_PASSWORD',getenv('OJ_BACKUP_TEST_SECRET'));
define('DB_CHARSET','utf8mb4'); define('DB_COLLATE',''); $table_prefix='wpf_';
define('WP_HOME','http://127.0.0.1:%d'); define('WP_SITEURL',WP_HOME); define('WP_HTTP_BLOCK_EXTERNAL',true); define('DISABLE_WP_CRON',true);
define('OJ_AI_WEB_ROOT',__DIR__); define('OJ_AI_PRIVATE_STORAGE_DIR',dirname(__DIR__).'/private');
$pin=OJ_AI_PRIVATE_STORAGE_DIR.'/fixture.pin'; if(is_file($pin)) define('OJ_AI_DASHBOARD_BACKUP_PIN',trim(file_get_contents($pin)));
foreach(['AUTH_KEY','SECURE_AUTH_KEY','LOGGED_IN_KEY','NONCE_KEY','AUTH_SALT','SECURE_AUTH_SALT','LOGGED_IN_SALT','NONCE_SALT'] as $key)
    define($key,hash_hmac('sha256',$key,getenv('OJ_BACKUP_TEST_SECRET')));
if (!defined('ABSPATH')) define('ABSPATH',__DIR__.'/'); require ABSPATH.'wp-settings.php';
""" % (dbp, web), encoding="utf-8")
        php = [str(PHP), "-n", "-d", "memory_limit=384M", "-d", "extension_dir=" + str(PHP.parent / "ext")]
        for ext in ["mysqli", "mbstring", "openssl", "curl", "fileinfo", "zip", "intl", "pdo_mysql", "gd"]:
            php.extend(["-d", "extension=" + ext])

        def phase(name, *extra, common=False):
            args = php + [str(HERE / ("site-fixture.php" if common else "ai-site.php")), name, *extra]
            p = subprocess.run(args, env=env, capture_output=True, timeout=180)
            if p.returncode or (not common and b"DONE" not in p.stdout.splitlines()):
                raise RuntimeError(name + ": " + (p.stderr + p.stdout).decode(errors="replace").replace(secret, "[redacted]")[-2000:])
            return p.stdout.decode()

        def state():
            return json.loads(phase("inspect").split("STATE ")[1].splitlines()[0])

        with (base / "services.log").open("wb") as log:
            subprocess.run([str(DB / "mariadb-install-db.exe"), "--datadir=" + str(base / "db"), "--port=" + str(dbp),
                            "--password=" + secret], stdout=log, stderr=log, check=True)
            with process([str(DB / "mariadbd.exe"), "--no-defaults", "--datadir=" + str(base / "db"),
                          "--bind-address=127.0.0.1", "--port=" + str(dbp), "--console"], env, log, dbp):
                sql = """$db=new mysqli('127.0.0.1','root',getenv('OJ_BACKUP_TEST_SECRET'),'',(int)$argv[1]); $db->query('CREATE DATABASE oj_backup_test CHARACTER SET utf8mb4');"""
                subprocess.run(php + ["-r", sql, str(dbp)], env=env, check=True)
                phase("install", common=True)
                phase("prepare", common=True)
                phase("activate")
                phase("seed")
                original = state()[0]
                assert original and json.loads(original["note_json"])["text"] == "synthetic backup note"
                cookie = phase("cookie", common=True).split("COOKIES ")[1].strip()
                pin = next(line[4:] for line in phase("pin").splitlines() if line.startswith("PIN "))
                assert re.fullmatch(r"v1:[0-9a-f]{64}", pin)
                print("PASS: original OJAI activation, schema ledger and first configuration seed yielded review PIN", flush=True)
                with process(php + ["-S", f"127.0.0.1:{web}", "-t", str(site)], env, log, web):
                    def request(fields=None, data=None, status=200, contains=b""):
                        code, body = post(web, cookie, fields, data)
                        if code != status or contains not in body:
                            # Show the plugin's explanatory paragraph, not hidden fields, cookies or archives.
                            msg = re.search(rb'<h1>[^<]+</h1><p>([^<]*)</p>', body)
                            raise AssertionError((fields and fields.get("action"), code, msg[1].decode() if msg else "unexpected response"))
                        return body

                    forms = Forms(request()).forms
                    download = forms["oj_plugin_backup_download"]
                    preview = forms["oj_plugin_backup_preview"]
                    def select(slug):
                        return {**download, "plugins[]": slug}
                    def confirm(plan):
                        return {**Forms(plan).forms["oj_plugin_backup_restore"], "approve": "1"}
                    denied = "백업 승인이 없습니다".encode()
                    wrong = "백업 승인값이 현재 설치와 다릅니다".encode()
                    missing = "원래 평가·실행 행".encode()
                    request(select("oj-concept-lab"), contains=b"OJDATA1\n")
                    request(select("oj-ai-dashboard"), status=422, contains=denied)
                    pinfile = private / "fixture.pin"
                    pinfile.write_text("v1:" + "0"*64, encoding="ascii")
                    request(select("oj-ai-dashboard"), status=422, contains=wrong)
                    pinfile.write_text(pin, encoding="ascii")
                    archive = request(select("oj-ai-dashboard"))
                    assert archive.startswith(b"OJDATA1\n") and b"synthetic backup note" not in archive
                    print("PASS: AI-only download requires the matching PIN; unselected AI does not block another plugin", flush=True)
                    phase("mutate")
                    plan = request(preview, archive, contains=b"oj-ai-dashboard:oj_ai_student_note_revisions")
                    assert state() == [None, "fixture-parent", "after"]
                    pinfile.unlink()
                    request(confirm(plan), archive, 422, denied)
                    pinfile.write_text(pin, encoding="ascii")
                    phase("drop-parent")
                    request(confirm(plan), archive, 422, missing)
                    request(preview, archive, 422, missing)
                    assert state() == [None, None, "after"]
                    phase("return-parent")
                    plan = request(preview, archive, contains=b"oj-ai-dashboard:oj_ai_student_note_revisions")
                    assert state() == [None, "after-backup", "after"]
                    request(confirm(plan), archive, contains="데이터 복구 완료".encode())
                    assert state() == [original, "after-backup", "after"]
                    print("PASS: read-only preview, apply-time PIN and parent rechecks, missing-parent preview refusal,"
                          " full synthetic note row restored; excluded parent and unrelated option unchanged.", flush=True)

                    def grades():
                        return json.loads(phase("read-grades").split("GRADES ")[1].splitlines()[0])
                    phase("seed-grades")
                    saved = grades()
                    assert saved[0]["candidate_score"] == "87.5000"
                    archive = request(select("oj-ai-dashboard"))
                    assert archive.startswith(b"OJDATA1\n")
                    phase("edit-grades")
                    edited = grades()
                    assert edited[0]["candidate_score"] == "31.2500" and edited[1]["summary"] != saved[1]["summary"]
                    for parent_type in ["worksheet", "submission", "run"]:
                        plan = request(preview, archive, contains=b"oj-ai-dashboard:oj_ai_submission_evaluation_results")
                        assert grades() == edited
                        phase("change-parent-id", parent_type)
                        request(confirm(plan), archive, 422, missing)
                        assert grades() == edited
                        request(preview, archive, 422, missing)
                        assert grades() == edited
                        phase("reset-parent-id", parent_type)
                        print("PASS: same numeric ID, different public_id: preview and apply rejected; both grade rows unchanged:",
                              parent_type, flush=True)
                    plan = request(preview, archive)
                    request(confirm(plan), archive, contains="데이터 복구 완료".encode())
                    assert grades() == saved and state() == [original, "after-backup", "after"]
                    print("PASS: complete worksheet and submission result rows restored with their original parent identities.")


if __name__ == "__main__":
    if not __debug__:
        raise SystemExit("Run without -O; assertions are required.")
    run()
