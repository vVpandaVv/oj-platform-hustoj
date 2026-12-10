"""Run the upload fixture with real WordPress and a disposable loopback MariaDB."""
from __future__ import annotations

import argparse
import json
import os
from pathlib import Path
import secrets
import shutil
import socket
import subprocess
import sys
import tempfile
import time


def main() -> None:
    parser = argparse.ArgumentParser()
    parser.add_argument('--php', default='D:/php/php.exe')
    parser.add_argument('--core', default='')
    parser.add_argument('--preview-output', default='')
    args = parser.parse_args()
    addon = Path(__file__).resolve().parents[1]
    workspace = addon.parent
    cache = workspace / '_notes/tmp/oj-ml-1.0-integration'
    dbbin = Path(os.environ.get('OJ_WEBZINE_MARIADB_BIN', str(cache / 'db/mariadb-11.4.10-winx64/bin'))).resolve()
    wordpress = Path(os.environ.get('OJ_WEBZINE_WORDPRESS_ROOT', str(cache / 'wp71/wordpress'))).resolve()
    core = Path(args.core).resolve() if args.core else workspace / 'oj-integration-rebuild/oj-platform'
    for required in (dbbin / 'mariadb-install-db.exe', dbbin / 'mariadbd.exe', wordpress / 'wp-settings.php', core / 'src/Kernel/Addon/WebzineHost.php', Path(args.php)):
        if not required.is_file():
            raise RuntimeError('Required WordPress DB integration runtime unavailable: ' + str(required))
    flags = getattr(subprocess, 'CREATE_NO_WINDOW', 0)
    with socket.socket() as reserved:
        reserved.bind(('127.0.0.1', 0))
        port = reserved.getsockname()[1]

    def listening() -> bool:
        with socket.socket() as probe:
            return probe.connect_ex(('127.0.0.1', port)) == 0

    # TemporaryDirectory owns exactly this fresh directory; no existing DB is used.
    temporary_root = workspace / '_notes/tmp'
    temporary_root.mkdir(parents=True, exist_ok=True)
    with tempfile.TemporaryDirectory(prefix='oj-webzine-wordpress-', dir=temporary_root) as temporary:
        work = Path(temporary).resolve()
        if work.parent != temporary_root.resolve() or not work.name.startswith('oj-webzine-wordpress-'):
            raise RuntimeError('Disposable runtime escaped the project temporary directory.')
        password = secrets.token_hex(24)
        config = work / 'connection.json'
        config.write_text(json.dumps(dict(host='127.0.0.1', port=port, password=password)), encoding='utf-8')
        content = work / 'content'
        target = content / 'plugins/oj-science-webzine'
        target.mkdir(parents=True)
        for name in ('oj-science-webzine.php', 'module.php', 'plugin-package.php', 'src', 'assets', 'resources'):
            source = addon / name
            if source.is_dir():
                shutil.copytree(source, target / name)
            else:
                shutil.copy2(source, target / name)
        env = os.environ.copy()
        env.update(OJ_WEBZINE_TEST_CONFIG=str(config), OJ_WEBZINE_TEST_CONTENT=str(content), OJ_WEBZINE_WORDPRESS_ROOT=str(wordpress), OJ_WEBZINE_TEST_CORE=str(core), OJ_WEBZINE_TEST_WORK=str(work), OJ_WEBZINE_TEST_PREVIEW=args.preview_output, PYTHON_BINARY=sys.executable)
        # Ensure developer settings never select an existing private storage path.
        for key in list(env):
            if key.startswith('OJ_WEBZINE_') and not key.startswith('OJ_WEBZINE_TEST_') and key != 'OJ_WEBZINE_WORDPRESS_ROOT':
                env.pop(key)
        process = None
        try:
            initialized = subprocess.run([str(dbbin / 'mariadb-install-db.exe'), '--datadir=' + str(work / 'data'), '--password=' + password, '--port=' + str(port)], capture_output=True, creationflags=flags, timeout=60)
            if initialized.returncode:
                raise RuntimeError('Disposable MariaDB initialization failed: ' + initialized.stderr.decode('utf-8', errors='replace').replace(password, '[redacted]'))
            with (work / 'database.log').open('wb') as log:
                process = subprocess.Popen([str(dbbin / 'mariadbd.exe'), '--no-defaults', '--basedir=' + str(dbbin.parent), '--datadir=' + str(work / 'data'), '--bind-address=127.0.0.1', '--port=' + str(port), '--max-allowed-packet=67108864', '--console'], stdout=log, stderr=subprocess.STDOUT, creationflags=flags)
            for _ in range(150):
                if process.poll() is not None:
                    raise RuntimeError('Owned MariaDB stopped during startup: ' + (work / 'database.log').read_text(errors='replace').replace(password, '[redacted]'))
                if listening():
                    break
                time.sleep(0.1)
            else:
                raise RuntimeError('Owned MariaDB did not become ready.')
            fixture = addon / 'tests/wordpress-upload.php'
            commands = [
                [args.php, '-n', '-d', 'extension_dir=' + str(Path(args.php).resolve().parent / 'ext'), '-d', 'extension=mysqli', '-d', 'extension=mbstring', str(fixture)],
                [args.php, '-n', '-d', 'disable_functions=mb_check_encoding,simplexml_load_string', str(fixture), '--extensions', str(target / 'module.php')],
                [args.php, '-n', str(fixture), '--extensions', str(target / 'module.php'), 'mbstring'],
                [args.php, '-n', '-d', 'extension_dir=' + str(Path(args.php).resolve().parent / 'ext'), '-d', 'extension=mbstring', '-d', 'disable_functions=simplexml_load_string', str(fixture), '--extensions', str(target / 'module.php'), 'SimpleXML'],
            ]
            for command in commands:
                result = subprocess.run(command, cwd=addon, env=env, capture_output=True, creationflags=flags, timeout=180)
                output = (result.stdout + result.stderr).decode('utf-8', errors='replace').replace(password, '[redacted]')
                print(output, end='' if output.endswith('\n') else '\n', flush=True)
                if result.returncode:
                    raise RuntimeError('Native WordPress integration failed (exit ' + str(result.returncode) + ').')
        finally:
            if process is not None and process.poll() is None:
                process.terminate()
                try:
                    process.wait(timeout=15)
                except subprocess.TimeoutExpired:
                    process.kill()
                    process.wait(timeout=15)
        if listening():
            raise RuntimeError('Owned MariaDB did not stop.')
    print('PASS: disposable WordPress/MariaDB runtime stopped and removed; no production connection or SQLite driver.')


if __name__ == '__main__':
    main()
