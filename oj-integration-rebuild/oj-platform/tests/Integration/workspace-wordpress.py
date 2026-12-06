"""Run the class workspace add-on lifecycle on an isolated local WordPress/MariaDB installation."""
import argparse
import json
import os
from pathlib import Path
import secrets
import shutil
import socket
import subprocess
import tempfile
import time


def main():
    here = Path(__file__).resolve()
    plugins = here.parents[4]
    kit = plugins / "_notes/tmp/oj-ml-1.0-integration"
    parser = argparse.ArgumentParser()
    parser.add_argument("--wp", type=Path, default=kit / "wp71/wordpress")
    parser.add_argument("--db-bin", type=Path, default=kit / "db/mariadb-11.4.10-winx64/bin")
    parser.add_argument("--php", type=Path, default=kit / "php83/php.exe")
    parser.add_argument("--matrix", action="store_true", help="Boot each workspace provider with only the core plugin active alongside it")
    parser.add_argument("--gradebook", action="store_true", help="Additionally verify real group records on the typing provider")
    parser.add_argument("--learning-routes", action="store_true", help="Exercise optional Judge DB and submission privacy under real WP roles")
    parser.add_argument("--setup-inspection", action="store_true", help="Measure two pending boots and verify an explicit additive repair")
    args = parser.parse_args()
    if not (args.wp / "wp-settings.php").is_file() or not args.php.is_file():
        raise SystemExit("Local WordPress and PHP fixtures are required.")
    hide = getattr(subprocess, "CREATE_NO_WINDOW", 0)
    with tempfile.TemporaryDirectory(prefix="oj-workspace-") as tmp:
        work = Path(tmp).resolve()
        if work.parent != Path(tempfile.gettempdir()).resolve():
            raise RuntimeError("Unexpected test root")
        plugin_dir = work / "content/plugins"
        plugin_dir.mkdir(parents=True)
        (work / "private").mkdir(mode=0o700)
        for name, src in (("oj-platform", here.parents[2]), ("readcontents-library", plugins / "readcontents-library"), ("oj-network-lab", plugins / "oj-network-lab")):
            shutil.copytree(src, plugin_dir / name, ignore=shutil.ignore_patterns(".git", "_notes", "tests", "docs", "node_modules", ".cache"))
        with socket.socket() as sock:
            sock.bind(("127.0.0.1", 0))
            port = str(sock.getsockname()[1])
        passwd = secrets.token_hex(24)
        data = str(work / "db")
        init = subprocess.run([str(args.db_bin / "mariadb-install-db.exe"), "--datadir="+data, "--password="+passwd, "--port="+port],
                              stdout=subprocess.PIPE, stderr=subprocess.STDOUT, creationflags=hide, timeout=120)
        if init.returncode:
            raise RuntimeError("Cannot initialize disposable MariaDB")
        with (work / "maria.log").open("wb") as log:
            server = subprocess.Popen([str(args.db_bin / "mariadbd.exe"), "--datadir="+data, "--bind-address=127.0.0.1", "--port="+port, "--console"],
                                      stdout=log, stderr=subprocess.STDOUT, creationflags=hide)
        try:
            for _ in range(150):
                with socket.socket() as sock:
                    if sock.connect_ex(("127.0.0.1", int(port))) == 0: break
                if server.poll() is not None: raise RuntimeError("Private MariaDB stopped")
                time.sleep(.15)
            else: raise RuntimeError("Private MariaDB did not start")
            env = dict(os.environ, OJW_PASS=passwd, OJW_ROOT=str(work), OJW_WP=str(args.wp.resolve()), OJW_PORT=port)
            if args.learning_routes: env["OJW_PREGRANT_TEACH"] = "1"
            cmd = [str(args.php), "-d", "memory_limit=512M", "-d", "extension_dir="+str(args.php.parent / "ext")]
            for ex in ("mysqli", "mbstring", "openssl", "curl", "fileinfo", "zip", "intl", "pdo_mysql"):
                cmd += ["-d", "extension="+ex]
            def run(phase):
                result = subprocess.run(cmd + [str(here.with_suffix(".php")), phase], env=env, capture_output=True,
                                        encoding="utf-8", errors="replace", creationflags=hide, timeout=180)
                if result.returncode:
                    raise RuntimeError(phase+": "+(result.stdout+result.stderr).replace(passwd,"[redacted]")[-2200:])
                print(phase+": "+result.stdout.strip()[-650:], flush=True)
            for phase in ("install", "both", "no-reader", "restored", "no-network", "core-only"):
                run(phase)
            if args.learning_routes:
                env["OJW_ENTRY"] = "oj-network-lab/oj-network-lab.php"
                for phase in ("enable-one", "verify-one", "learning-routes"):
                    run(phase)
            if args.setup_inspection:
                shutil.copytree(here.parents[3] / "oj-research", plugin_dir / "oj-research",
                                ignore=shutil.ignore_patterns("tests", "docs", "node_modules"))
                env["OJW_ENTRY"] = "oj-research/oj-research.php"
                for phase in ("enable-one", "pending-setup", "pending-setup", "repair-setup", "ready-setup"):
                    run(phase)
            if args.matrix or args.gradebook:
                adapters = {"readcontents-library","oj-network-lab","oj-os-lab","oj-logic-lab","oj-code-arena",
                            "focus-tracker","edu-games","oj-ml-playgrounds","oj-code-lab","oj-ai-dashboard",
                            "oj-primm","oj-essay-interview","oj-physical-computing","learning-materials","teaching-tools","oj-concept-lab"}
                index = json.loads((plugins / "_release-kit/plugins.json").read_text(encoding="utf-8"))
                if not args.matrix: adapters = {"edu-games"}
                if args.gradebook: env["OJW_GRADEBOOK"] = "1"
                for entry in index["plugins"]:
                    slug = entry["id"]
                    if slug not in adapters: continue
                    adapters.remove(slug)
                    src = plugins / entry["source"]
                    dest = plugin_dir / slug
                    if not dest.exists():
                        shutil.copytree(src, dest, ignore=shutil.ignore_patterns(".git", "_notes", "tests", "docs", "node_modules", ".cache"))
                    env["OJW_ENTRY"] = slug + "/" + entry["mainFile"]
                    run("enable-one")
                    run("verify-one")
                if adapters: raise RuntimeError("Missing release definitions: "+str(sorted(adapters)))
        finally:
            server.terminate()
            try: server.wait(20)
            except subprocess.TimeoutExpired:
                server.kill()
                server.wait(10)

if __name__ == "__main__":
    main()
