"""Run the packaged-file selection through the existing disposable DB rehearsal."""
import hashlib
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
import zipfile

here = Path(__file__).resolve().parent
plugin = here.parent
root = plugin.parent
import argparse
parser = argparse.ArgumentParser()
parser.add_argument('--previous', required=True)
parser.add_argument('--report', type=Path, required=True)
args = parser.parse_args()
import re
if not re.fullmatch(r'\d+\.\d+\.\d+(?:-rc\.[1-9]\d*)?', args.previous):
    parser.error('previous must be a released stable or numbered RC version')
sys.path.insert(0, str(plugin / 'scripts'))
from build_release import package_files, reviewed_additional_permission, reviewed_datasets, reviewed_vendor_files

runtime = root / '_notes/tmp/oj-ml-1.0-integration'
db_bin = runtime / 'db/mariadb-11.4.10-winx64/bin'
port = 33368
with socket.socket() as probe:
    if probe.connect_ex(('127.0.0.1', port)) == 0:
        sys.exit('Test port in use; no action taken.')
old = root / '_releases/oj-code-lab' / args.previous / ('oj-code-lab-' + args.previous + '.zip')
pinned_hash = old.with_suffix('.zip.sha256').read_text().split()[0].lower()
if hashlib.sha256(old.read_bytes()).hexdigest() != pinned_hash:
    sys.exit('Old ZIP hash mismatch.')
files = package_files(plugin, reviewed_datasets(plugin))
reviewed_vendor_files(plugin, files)
reviewed_additional_permission(plugin, files)
candidate = {rel.as_posix(): hashlib.sha256(path.read_bytes()).hexdigest() for path, rel in files}
flags = getattr(subprocess, 'CREATE_NO_WINDOW', 0)
parent = Path(tempfile.gettempdir()).resolve()
with tempfile.TemporaryDirectory(prefix='ocl-candidate-rehearsal-', dir=parent) as tmp:
    work = Path(tmp).resolve()
    assert work.parent == parent and work.name.startswith('ocl-candidate-rehearsal-')
    with zipfile.ZipFile(old) as archive:
        archive.extractall(work / 'before')
    for path, rel in files:
        dest = work / 'after/oj-code-lab' / rel
        dest.parent.mkdir(parents=True, exist_ok=True)
        shutil.copyfile(path, dest)
    data = work / 'db'
    password = secrets.token_hex(24)
    setup = subprocess.run([db_bin / 'mariadb-install-db.exe', '--datadir='+str(data),
                            '--password='+password, '--port='+str(port)], capture_output=True, creationflags=flags)
    if setup.returncode:
        sys.exit('Could not initialize the local rehearsal database.')
    config = work / 'config.json'
    config.write_text(json.dumps(dict(host='127.0.0.1', port=port, user='root', password=password)), encoding='utf-8')
    db = subprocess.Popen([db_bin / 'mariadbd.exe', '--datadir='+str(data), '--bind-address=127.0.0.1',
                           '--port='+str(port), '--max-allowed-packet=67108864'], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, creationflags=flags)
    try:
        for _ in range(150):
            if db.poll() is not None:
                sys.exit('Local rehearsal database did not start.')
            with socket.socket() as probe:
                if probe.connect_ex(('127.0.0.1', port)) == 0:
                    break
            time.sleep(0.1)
        result = subprocess.run([sys.executable, plugin/'tests/operations-rehearsal.py', '--php', runtime/'php83/php.exe',
            '--php-ext', runtime/'php83/ext', '--wp', runtime/'wp71/wordpress', '--platform', root/'oj-integration-rebuild/oj-platform',
            '--old-plugin', work/'before/oj-code-lab', '--new-plugin', work/'after/oj-code-lab', '--db-bin', db_bin,
            '--config', config, '--work-dir', work/'trial', '--db-port', str(port), '--fresh-sample-keys', 'penguins'],
            capture_output=True, text=True, encoding='utf-8', errors='replace', timeout=360, creationflags=flags)
        print((result.stdout + result.stderr).replace(password, '[redacted]'))
        if result.returncode:
            sys.exit(result.returncode)
        report = json.loads((work/'trial/operations-rehearsal.json').read_text(encoding='utf-8'))
        report.update(scope='Local loopback only: prior production version ZIP to candidate package files; not a site backup.', candidate_files=candidate)
        args.report.parent.mkdir(parents=True, exist_ok=True)
        args.report.write_text(json.dumps(report, ensure_ascii=False, indent=2)+'\n', encoding='utf-8')
    finally:
        db.terminate()
        try:
            db.wait(timeout=20)
        except subprocess.TimeoutExpired:
            db.kill()
            db.wait()
