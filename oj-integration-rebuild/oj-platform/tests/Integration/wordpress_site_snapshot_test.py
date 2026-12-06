"""Run directly for guard tests; --live adds a disposable Windows WordPress/MariaDB round trip."""
import argparse
from contextlib import contextmanager
import hashlib
import importlib.util
import os
from pathlib import Path
import secrets
import shutil
import socket
import subprocess
import sys
import tempfile
import time
import unittest

TOOL = Path(__file__).resolve().parents[2] / "tools/i00/wordpress_site_snapshot.py"
spec = importlib.util.spec_from_file_location("site_snapshot", TOOL)
ops = importlib.util.module_from_spec(spec)
spec.loader.exec_module(ops)


class Guards(unittest.TestCase):
    def test_paths(self):
        for name in ("..", ".", "/abs", "sub/file", "a:b", "a\\b", "NUL.txt", "name.", "a "):
            with self.subTest(name=name), self.assertRaises(ValueError):
                ops.name_ok(name)
        with tempfile.TemporaryDirectory() as tmp:
            p = Path(tmp)
            with self.assertRaises(ValueError):
                ops.checked_path(p, new=True)
            with self.assertRaises(ValueError):
                ops.separate(p, p / "sub")
            (p / "wp-load.php").touch()
            with self.assertRaises(ValueError):
                ops.checked_path(p / "backup", new=True)
            os.link(p / "wp-load.php", p / "alias")
            with self.assertRaises(ValueError):
                ops.kind(p / "alias")

    def test_no_link_traversal(self):
        with tempfile.TemporaryDirectory() as tmp:
            base = Path(tmp)
            (base / "elsewhere").mkdir()
            link = base / "link"
            if os.name == "nt":
                subprocess.run(["powershell.exe", "-NoProfile", "-Command",
                                "New-Item -ItemType Junction -Path link -Target elsewhere | Out-Null"],
                               cwd=base, check=True)
            else:
                link.symlink_to(base / "elsewhere", target_is_directory=True)
            with self.assertRaises(ValueError):
                ops.checked_path(link / "restored", new=True)
            self.assertFalse((base / "elsewhere/restored").exists())


def native(args, *, env=None, **kwargs):
    return subprocess.run(args, env=env, check=True, **kwargs)


@contextmanager
def server(bin_dir, data, env):
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        port = sock.getsockname()[1]
    native([bin_dir / "mariadb-install-db.exe", f"--datadir={data}", f"--port={port}",
            "--password=" + env["MYSQL_PWD"]], stdout=subprocess.DEVNULL)
    flags = subprocess.CREATE_NO_WINDOW
    with (data.parent / (data.name + ".log")).open("wb") as log:
        proc = subprocess.Popen([bin_dir / "mariadbd.exe", "--no-defaults", "--console",
                                 f"--datadir={data}", "--bind-address=127.0.0.1", f"--port={port}",
                                 "--event-scheduler=OFF"], stdout=log, stderr=log, creationflags=flags)
        try:
            client = [bin_dir / "mariadb.exe", "--no-defaults", "--host=127.0.0.1", "--protocol=tcp",
                      "--user=root", f"--port={port}", "--skip-ssl", "--batch", "--skip-column-names",
                      "--default-character-set=utf8mb4"]

            def query(sql):
                return native([*client, "--execute=" + sql], env=env, capture_output=True).stdout.decode("utf-8").strip()

            for _ in range(100):
                if proc.poll() is not None:
                    raise RuntimeError("Disposable MariaDB exited during startup")
                try:
                    actual = query("SELECT @@datadir")
                except subprocess.CalledProcessError:
                    time.sleep(0.1)
                    continue
                if Path(actual).resolve() != data.resolve():
                    raise RuntimeError("Wrong server; no writes attempted")
                break
            else:
                raise RuntimeError("Disposable MariaDB startup timed out")
            yield port, query
        finally:
            if proc.poll() is None:
                # Stop only the process started by this test.
                proc.terminate()
            proc.wait(timeout=30)


def rehearsal(args):
    clean = Path(args.wordpress_dist).resolve()
    if (clean / "wp-config.php").exists() or not (clean / "wp-settings.php").is_file():
        raise ValueError("Use only a trusted, unconfigured WordPress distribution")
    bin_dir = Path(args.bin_dir).resolve()
    env = {**os.environ, "MYSQL_PWD": secrets.token_hex(16), "PYTHONDONTWRITEBYTECODE": "1"}
    with tempfile.TemporaryDirectory(prefix="oj-wp-recovery-") as tmp:
        base = Path(tmp)
        with server(bin_dir, base / "source-db", env) as (source_port, source), server(
                bin_dir, base / "target-db", env) as (target_port, target):
            site = base / "source-root"
            shutil.copytree(clean, site)
            source("CREATE DATABASE rehearsal_wp CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci")
            config = site / "wp-config.php"
            config.write_text(f"""<?php
define('DB_NAME','rehearsal_wp');
define('DB_HOST','127.0.0.1:{source_port}');
define('DB_USER','root');
define('DB_PASSWORD','{env['MYSQL_PWD']}');
define('DB_CHARSET','utf8mb4');
define('DB_COLLATE','');
define('WP_HOME','http://127.0.0.1.invalid');
define('WP_SITEURL', WP_HOME);
define('WP_HTTP_BLOCK_EXTERNAL',true);
define('DISABLE_WP_CRON',true);
define('OJ_RECOVERY_MARKER','snapshot');
$table_prefix='trial_';
require_once ABSPATH . 'wp-settings.php';
""", encoding="utf8")
            php = [args.php, "-dextension_dir=" + args.php_extensions, "-dextension=mysqli", "-dextension=openssl"]
            native([*php, "-r", """define('WP_INSTALLING', true); $_SERVER['HTTP_HOST']='127.0.0.1.invalid';
$_SERVER['REQUEST_URI']='/'; require 'wp-load.php'; require_once ABSPATH.'wp-admin/includes/upgrade.php';
add_filter('pre_wp_mail','__return_true'); wp_install('Fixture','fixture','a@example.invalid',false,'','local-only');
update_option('oj_snapshot_marker','snapshot');"""], cwd=site)
            source("CREATE TABLE rehearsal_wp.oj_unprefixed (id INT PRIMARY KEY, v VARBINARY(20)); "
                   "INSERT INTO rehearsal_wp.oj_unprefixed VALUES (1,0x00FF010A)")
            upload = Path("wp-content/uploads/oj-recovery.bin")
            (site / upload).parent.mkdir(exist_ok=True)
            (site / upload).write_bytes(bytes(range(256)))
            (site / ".htaccess").write_bytes(b"# snapshot\n")
            (site / "empty").mkdir()
            config_digest = hashlib.sha256(config.read_bytes()).hexdigest()
            bundle, dest = base / "snapshot", base / "offline-restored"
            common = ["--bin-dir", str(bin_dir), "--user", "root", "--operator", "synthetic-rehearsal",
                      "--bundle", str(bundle), "--local-no-tls"]
            snap = ["snapshot", *common, "--root", str(site), "--port", str(source_port), "--database",
                    "rehearsal_wp", "--writers-stopped", "--encrypted-storage"]

            def cli(command, *, fail=None):
                r = subprocess.run([sys.executable, "-B", TOOL, *command], env=env, capture_output=True)
                if fail is not None:
                    if not r.returncode or fail not in r.stderr.decode(errors="replace"):
                        raise AssertionError(f"Expected refusal: {fail}; {r.stderr!r}")
                elif r.returncode:
                    raise RuntimeError(r.stderr.decode(errors="replace"))
                return r.stdout.decode()

            cli(snap[:-1], fail="Confirm encrypted storage")
            pin = cli(snap).strip().split()[-1]
            cli(snap, fail="already exists")
            restore = ["restore", *common, "--port", str(target_port), "--database", "restored_wp_test",
                       "--new-root", str(dest), "--confirmed-isolated-target", "--manifest-sha256", pin]
            cli(restore[:-1] + ["0" * 64], fail="Manifest pin mismatch")
            cli([*restore, "--port", str(source_port)], fail="collision")
            cli([*restore, "--database", "not_a_test_target"], fail="end in _test")
            cli([x for x in restore if x != "--confirmed-isolated-target"], fail="isolation")
            backed_up = bundle / "root" / upload
            backed_up.write_bytes(b"untrusted")
            cli(restore, fail="File tree digest")
            backed_up.write_bytes(bytes(range(256)))
            sql = bundle / "wordpress.sql"
            sql_size = sql.stat().st_size
            with sql.open("ab") as f:
                f.write(b"\n")
            cli(restore, fail="dump size or digest")
            with sql.open("r+b") as f:
                f.truncate(sql_size)
            if dest.exists() or "restored_wp_test" in target("SHOW DATABASES").splitlines():
                raise AssertionError("Failed preflight wrote a destination")

            source("UPDATE rehearsal_wp.oj_unprefixed SET v=0x01 WHERE id=1; "
                   "UPDATE rehearsal_wp.trial_options SET option_value='changed' WHERE option_name='oj_snapshot_marker'")
            config.write_bytes(config.read_bytes() + b"// changed\n")
            (site / upload).write_bytes(b"changed")
            print(cli(restore).strip())
            cli(restore, fail="already exists")
            cli([*restore, "--new-root", str(base / "another")], fail="instance not empty")
            if (target("SELECT HEX(v) FROM restored_wp_test.oj_unprefixed") != "00FF010A"
                    or target("SELECT option_value FROM restored_wp_test.trial_options WHERE option_name='oj_snapshot_marker'") != "snapshot"
                    or hashlib.sha256((dest / "wp-config.php").read_bytes()).hexdigest() != config_digest
                    or (dest / upload).read_bytes() != bytes(range(256))
                    or (dest / ".htaccess").read_bytes() != b"# snapshot\n"
                    or not (dest / "empty").is_dir() or (base / "another").exists()):
                raise AssertionError("DB or root recovery mismatch")
            # Only after checking the original config bytes, point the offline copy at the test DB.
            restored_config = dest / "wp-config.php"
            restored_config.write_text(restored_config.read_text(encoding="utf8")
                                       .replace("'rehearsal_wp'", "'restored_wp_test'")
                                       .replace(f":{source_port}'", f":{target_port}'"), encoding="utf8")
            native([*php, "-r", """$_SERVER['HTTP_HOST']='127.0.0.1.invalid'; $_SERVER['REQUEST_URI']='/';
require 'wp-load.php'; if (DB_NAME!=='restored_wp_test' || get_option('oj_snapshot_marker')!=='snapshot'
|| OJ_RECOVERY_MARKER!=='snapshot') exit(1); echo "Offline WordPress bootstrap: OK\n";"""], cwd=dest)
            print("Verified unprefixed binary row, WP option, config bytes, upload, dotfile and empty directory.")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--live", action="store_true")
    for opt in ("bin-dir", "wordpress-dist", "php", "php-extensions"):
        parser.add_argument("--" + opt, required="--live" in sys.argv)
    args = parser.parse_args()
    result = unittest.main(argv=[sys.argv[0]], exit=False)
    if not result.result.wasSuccessful():
        sys.exit(1)
    if args.live:
        rehearsal(args)
