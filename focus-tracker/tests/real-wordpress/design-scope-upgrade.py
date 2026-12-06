"""Isolated WP/MariaDB installer check using the immutable 1.5.2 runtime, then local source."""
import hashlib
import os
from pathlib import Path
import runpy
import secrets
import shutil
import subprocess
import tempfile
import zipfile

HERE = Path(__file__).resolve().parent
ROOT = HERE.parents[2]


def main():
    kit = runpy.run_path(str(ROOT / "integration-tests/plugin-backup/roundtrip.py"))
    old = ROOT / "_releases/focus-tracker/1.5.2/focus-tracker-1.5.2.zip"
    if hashlib.sha256(old.read_bytes()).hexdigest() != Path(str(old)+".sha256").read_text().split()[0].lower():
        raise ValueError("Unexpected baseline archive")
    with tempfile.TemporaryDirectory(prefix="ftk-scope-test-") as tmp:
        home = Path(tmp)
        plugins = home / "content/plugins"
        plugins.mkdir(parents=True)
        with zipfile.ZipFile(old) as archive:
            archive.extractall(plugins)
        port, secret = kit["port"](), secrets.token_hex(24)
        env = dict(os.environ, FT_SCOPE_ROOT=tmp, FT_SCOPE_WP=str(kit["WP"]), FT_SCOPE_SECRET=secret, FT_SCOPE_PORT=str(port))
        php = [kit["PHP"], "-n", "-d", "extension_dir="+str(kit["PHP"].parent / "ext")]
        for ext in ("mysqli", "mbstring", "openssl"):
            php.extend(("-d","extension="+ext))
        data = "--datadir="+str(home / "db")
        with (home / "db.log").open("wb") as log:
            subprocess.run([kit["DB"]/"mariadb-install-db.exe", data, "--password="+secret, "--port="+str(port)],
                           stdout=log, stderr=log, check=True, timeout=120)
            with kit["process"]([kit["DB"]/"mariadbd.exe","--no-defaults",data,"--bind-address=127.0.0.1","--port="+str(port)],env,log,port):
                for phase in ("install","baseline","upgrade"):
                    if phase == "upgrade":
                        dest = plugins / "focus-tracker"
                        dest.rename(home / "old-runtime")
                        dest.mkdir()
                        for item in ("focus-tracker.php","plugin-package.php","src","resources"):
                            source = ROOT / "focus-tracker" / item
                            (shutil.copytree if source.is_dir() else shutil.copy2)(source,dest / item)
                    result=subprocess.run([*php,HERE/"design-scope-upgrade.php",phase],env=env,capture_output=True,timeout=120)
                    if result.returncode:
                        raise RuntimeError((result.stderr+result.stdout).decode("utf-8","replace").replace(secret,"[redacted]")[-2200:])
                    print(result.stdout.decode("utf-8","replace").strip(),flush=True)


if __name__ == "__main__":
    main()
