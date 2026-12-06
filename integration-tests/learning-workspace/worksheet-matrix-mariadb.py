"""Run the 40x2 worksheet read against a new loopback-only MariaDB datadir; no site is used."""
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
    parser = argparse.ArgumentParser()
    parser.add_argument('--db-bin', type=Path, default=here.parents[2] / '_notes/tmp/oj-ml-1.0-integration/db/mariadb-11.4.10-winx64/bin')
    parser.add_argument('--php', type=Path, default=shutil.which('php'))
    args = parser.parse_args()
    if not args.php:
        parser.error('Supply --php with PDO SQLite and MySQL extensions')
    php = Path(args.php).resolve()
    hide = getattr(subprocess, 'CREATE_NO_WINDOW', 0)
    with tempfile.TemporaryDirectory(prefix='oj-worksheet-matrix-') as tmp:
        data = Path(tmp) / 'db'
        with socket.socket() as sock:
            sock.bind(('127.0.0.1', 0))
            port = str(sock.getsockname()[1])
        password = secrets.token_hex(24)
        init = subprocess.run([args.db_bin / 'mariadb-install-db.exe', '--datadir='+str(data),
                               '--password='+password, '--port='+port], capture_output=True, timeout=120, creationflags=hide)
        if init.returncode:
            raise RuntimeError('Could not initialize disposable MariaDB')
        with (Path(tmp) / 'maria.log').open('wb') as log:
            server = subprocess.Popen([args.db_bin / 'mariadbd.exe','--no-defaults','--datadir='+str(data),
                                       '--bind-address=127.0.0.1','--port='+port,'--console'], stdout=log, stderr=subprocess.STDOUT, creationflags=hide)
        try:
            for _ in range(200):
                with socket.socket() as sock:
                    if sock.connect_ex(('127.0.0.1', int(port))) == 0:
                        break
                if server.poll() is not None:
                    raise RuntimeError('Disposable MariaDB stopped before accepting connections')
                time.sleep(.1)
            else:
                raise RuntimeError('Timed out starting disposable MariaDB')
            cmd = [str(php), '-d', 'extension_dir='+str(php.parent / 'ext'), '-d', 'extension=pdo_sqlite',
                   '-d', 'extension=pdo_mysql', str(here.with_name('worksheet-matrix-fixture.php')), '40']
            result = subprocess.run(cmd, env=dict(os.environ, OJ_MATRIX_PORT=port, OJ_MATRIX_PASS=password),
                                    capture_output=True, encoding='utf-8', errors='replace', timeout=120, creationflags=hide)
            if result.returncode:
                raise RuntimeError((result.stderr+result.stdout).replace(password,'[redacted]')[-2500:])
            summary = json.loads(result.stdout.strip().splitlines()[-1])
            if 'MariaDB' not in summary['db'] or summary['records'] != 80 or summary['server_com_select'] != [1, 1]:
                raise AssertionError(summary)
            print(json.dumps(summary), flush=True)
        finally:
            server.terminate()
            try:
                server.wait(20)
            except subprocess.TimeoutExpired:
                server.kill()
                server.wait()


if __name__ == '__main__':
    main()
