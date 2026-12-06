"""Run the 1.3.2 -> working tree migration, native Chromium, and dump restore offline."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import secrets
import shutil
import socket
import subprocess
import tempfile
import time
import zipfile

ROOT = Path(__file__).resolve().parents[3]
TEST = Path(__file__).resolve().parent
KIT = ROOT / "_notes/tmp/oj-ml-1.0-integration"
BASE = "http://127.0.0.1:33918"


def save(path, data):
    path.write_text(json.dumps(data, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")


def digest(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


def overlay(source, dest, names):
    for name in names:
        item = source / name
        if item.is_dir():
            shutil.copytree(item, dest / name, dirs_exist_ok=True,
                            ignore=shutil.ignore_patterns("node_modules", ".git"))
        else:
            shutil.copy2(item, dest / name)


def run(args, timeout=300, **kwargs):
    return subprocess.run(args, check=True, timeout=timeout, **kwargs)


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--mysql-home", required=True, type=Path)
    parser.add_argument("--playwright", required=True, type=Path)
    parser.add_argument("--chrome", required=True, type=Path)
    parser.add_argument("--evidence", required=True, type=Path)
    a = parser.parse_args()
    evidence = a.evidence.resolve()
    if not evidence.is_relative_to(ROOT / "_notes/verification"):
        raise ValueError("Use a new directory below _notes/verification")
    for port in (33917, 33918):
        with socket.socket() as sock:
            sock.bind(("127.0.0.1", port))
    evidence.mkdir(parents=True, exist_ok=False)
    binaries = a.mysql_home.resolve() / "bin"
    mysqld = binaries / "mysqld.exe"
    php = [KIT / "php83/php.exe", "-d", "memory_limit=768M", "-d",
           "extension_dir=" + str(KIT / "php83/ext")]
    for ext in ("mysqli", "mbstring", "openssl", "curl", "fileinfo", "zip", "intl", "pdo_mysql", "gd"):
        php += ["-d", "extension=" + ext]
    old = ROOT / "_releases/focus-tracker/1.3.2/focus-tracker-1.3.2.zip"
    core = ROOT / "_releases/oj-platform/2.10.1/oj-platform-2.10.1.zip"
    with tempfile.TemporaryDirectory(prefix="ftk-native-workspace-") as tmp:
        home = Path(tmp)
        site = home / "wordpress"
        plugins = site / "wp-content/plugins"
        data = home / "mysql-data"
        private = home / "private"
        private.mkdir()
        cfg = home / "config.json"
        dbname = "focus_acceptance_" + secrets.token_hex(5)
        secret = secrets.token_hex(24)
        config = dict(wpPath=str(site), home=BASE, baseUrl=BASE, dbHost="127.0.0.1:33917",
                      dbName=dbname, dbUser="root", dbPassword=secret, outputDir=str(private),
                      admin=dict(login="native_teacher", username="native_teacher", password=secrets.token_hex(20)))
        save(cfg, config)
        env = dict(os.environ, FOCUS_TRACKER_REAL_WP_CONFIG=str(cfg), MYSQL_PWD=secret)
        client = ["--no-defaults", "--protocol=TCP", "--host=127.0.0.1", "--port=33917", "--user=root"]
        mysql = [binaries / "mysql.exe", *client]
        init = home / "init.sql"
        init.write_text("ALTER USER 'root'@'localhost' IDENTIFIED BY '" + secret + "';\n", encoding="ascii")
        daemon = [mysqld, "--no-defaults", "--basedir=" + str(binaries.parent), "--datadir=" + str(data)]
        with (home / "server.log").open("wb") as log:
            run([*daemon, "--initialize-insecure", "--console"], stdout=log, stderr=log)
            db = subprocess.Popen([*daemon, "--bind-address=127.0.0.1", "--port=33917", "--mysqlx=0",
                                   "--skip-log-bin", "--innodb-flush-log-at-trx-commit=2",
                                   "--init-file=" + str(init), "--console"], stdout=log, stderr=log)
            web = None
            try:
                for _ in range(90):
                    if not subprocess.run([*mysql, "-e", "SELECT 1"], env=env, capture_output=True).returncode:
                        break
                    if db.poll() is not None:
                        raise RuntimeError("Private mysqld exited before accepting authenticated connections")
                    time.sleep(1)
                else:
                    raise RuntimeError("Private mysqld readiness timed out")
                init.unlink()
                with zipfile.ZipFile(KIT / "wordpress71.zip") as z:
                    z.extractall(home)
                for package in (core, old):
                    with zipfile.ZipFile(package) as z:
                        z.extractall(plugins)
                overlay(ROOT / "oj-integration-rebuild/oj-platform", plugins / "oj-platform",
                        ["oj-platform.php", "src", "modules", "config", "templates", "resources"])

                def provision(phase):
                    print("Provision:", phase, flush=True)
                    run([*php, TEST / "provision.php", cfg, phase], env=env, stdout=subprocess.DEVNULL)

                def phase(name):
                    try:
                        run([*php, TEST / "workspace-native.php", name, evidence], env=env)
                    except subprocess.CalledProcessError:
                        debug = home / "wordpress-debug.log"
                        if debug.exists():
                            for line in debug.read_text(encoding="utf-8", errors="replace").splitlines()[-25:]:
                                if "Fatal error" in line or "Uncaught" in line:
                                    print(line.replace(secret, "[redacted]"), flush=True)
                        raise

                print("Installing WordPress and preparing native group", flush=True)
                for phase_name in ("install", "platform", "setup"):
                    provision(phase_name)
                run([*php, TEST / "participation-acceptance.php", "prepare"], env=env)
                provision("focus")
                phase("seed")
                phase("before")
                backup = home / "pre-upgrade.sql"
                with backup.open("wb") as out:
                    run([binaries / "mysqldump.exe", *client, "--single-transaction", "--no-tablespaces",
                         "--set-gtid-purged=OFF", "--skip-comments", dbname], stdout=out, env=env)
                dest = plugins / "focus-tracker"
                dest.rename(home / "baseline-plugin")
                dest.mkdir()
                overlay(ROOT / "focus-tracker", dest, ["focus-tracker.php", "plugin-package.php", "uninstall.php", "src", "resources"])
                phase("after")
                print("Opening the upgraded teacher console in Chromium", flush=True)
                web = subprocess.Popen([*php, "-S", "127.0.0.1:33918", "-t", site, TEST / "router.php"],
                                       env=env, stdout=log, stderr=log, cwd=site)
                browser_error = None
                try:
                    run(["node", TEST / "workspace-native.cjs", private / "participation-fixture.json", evidence,
                         a.playwright.resolve(), a.chrome.resolve()], env=env, timeout=720)
                except subprocess.CalledProcessError as exc:
                    browser_error = exc
                finally:
                    web.terminate()
                    web.wait(timeout=20)
                if browser_error is None:
                    phase("used")
                restored = dbname + "_restore"
                run([*mysql, "-e", "CREATE DATABASE " + restored + " CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"], env=env)
                with backup.open("rb") as inp:
                    run([*mysql, restored], stdin=inp, env=env)
                config_file = site / "wp-config.php"
                line = "define('DB_NAME', '" + dbname + "');"
                contents = config_file.read_text(encoding="utf-8")
                if contents.count(line) != 1:
                    raise RuntimeError("Unexpected disposable wp-config DB_NAME")
                config_file.write_text(contents.replace(line, line.replace(dbname, restored)), encoding="utf-8")
                config["dbName"] = restored
                save(cfg, config)
                dest.rename(home / "upgraded-plugin")
                (home / "baseline-plugin").rename(dest)
                phase("restored")
                if browser_error is not None:
                    raise browser_error
                save(evidence / "run.json", dict(mode="immutable 1.3.2 -> active source replacement, real WP init",
                     baselineZipSha256=digest(old), coreBaseZipSha256=digest(core), backupSha256=digest(backup),
                     backupBytes=backup.stat().st_size, rollback="dump restored to separate MySQL DB with original plugin",
                     externalSites=False, production=False))
            finally:
                if web is not None and web.poll() is None:
                    web.terminate()
                    web.wait(timeout=20)
                if db.poll() is None:
                    subprocess.run([binaries / "mysqladmin.exe", *client, "shutdown"], env=env, capture_output=True, timeout=30)
                    if db.poll() is None:
                        try:
                            db.wait(timeout=20)
                        except subprocess.TimeoutExpired:
                            db.terminate()
                            db.wait(timeout=20)
    print("Private site, credentials, dump and datadir removed.", flush=True)


if __name__ == "__main__":
    main()
