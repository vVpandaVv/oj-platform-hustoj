"""Replay a stalled synthetic assessment from the archived 2.16.10 release.

Run without arguments to test the working source before packaging. Pass the newly
packaged ZIP to run the same test against the installable PHP files.
"""
import argparse
from pathlib import Path
import shutil
import subprocess
import tempfile
import zipfile

addon = Path(__file__).resolve().parents[1]
repo = addon.parent
parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument("package", nargs="?", type=Path)
parser.add_argument("--php", default="php")
args = parser.parse_args()
old_zip = repo / "_releases/oj-essay-interview/2.16.10/oj-essay-interview-2.16.10.zip"
tmp_root = repo / "_notes/tmp"
if not tmp_root.resolve().is_relative_to(repo.resolve()):
    raise ValueError("Scratch path outside repository")
tmp_root.mkdir(parents=True, exist_ok=True)


def install(source, target):
    if source is None:
        shutil.copytree(addon / "src", target / "src")
    else:
        with zipfile.ZipFile(source) as archive:
            for src in archive.infolist():
                path = Path(src.filename)
                if src.is_dir() or path.parts[:2] != (addon.name, "src"):
                    continue
                dest = (target.parent / path).resolve()
                if not dest.is_relative_to(target / "src"):
                    raise ValueError("Archive path outside plugin")
                dest.parent.mkdir(parents=True, exist_ok=True)
                dest.write_bytes(archive.read(src))
    for name in ["store.php", "engine-recovery.php", "socratic-upgrade-replay.php", "support/PublicationRuntime.php"]:
        dest = target / "tests" / name
        dest.parent.mkdir(parents=True, exist_ok=True)
        shutil.copyfile(addon / "tests" / name, dest)


with tempfile.TemporaryDirectory(prefix="oral-upgrade-", dir=tmp_root) as scratch:
    root = Path(scratch).resolve()
    for variant in ["oj-platform-judge0", "oj-integration-rebuild/oj-platform"]:
        sdk = Path(variant) / "src/AddonApi/V1"
        shutil.copytree(repo / sdk, root / sdk)
    loader = Path("oj-integration-rebuild/oj-platform/src/Kernel/Autoloader.php")
    (root / loader.parent).mkdir(parents=True)
    shutil.copyfile(repo / loader, root / loader)
    snapshot = root / "synthetic-session.json"
    for phase, source in [("before", old_zip), ("after", args.package)]:
        target = root / addon.name
        install(source, target)
        print(f"{phase}: {source or 'working source'}", flush=True)
        subprocess.run([args.php, "-d", "extension=pdo_sqlite", str(target / "tests/socratic-upgrade-replay.php"),
                        phase, str(snapshot)], check=True, cwd=target)
        if root.parent != tmp_root.resolve() or target.resolve().parent != root or target.name != addon.name:
            raise ValueError("Unexpected cleanup path")
        shutil.rmtree(target)
