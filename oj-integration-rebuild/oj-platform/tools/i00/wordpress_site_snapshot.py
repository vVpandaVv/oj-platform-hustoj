"""Local MariaDB + WordPress root snapshot. Never load or execute the site's PHP."""
import argparse
import getpass
import hashlib
import json
import os
from pathlib import Path, PureWindowsPath
import re
import stat
import subprocess
import sys
from datetime import datetime, timezone


FORMAT = "oj-wordpress-local-v1"
SYSTEM = {"information_schema", "mysql", "performance_schema", "sys"}


def require(ok, message):
    if not ok:
        raise ValueError(message)


def name_ok(name):
    require(name not in {"", ".", ".."} and not name.endswith((" ", "."))
            and not PureWindowsPath(name).is_reserved()
            and not re.search(r'[<>:"/\\|?*\x00-\x1f]', name), "Unsafe file name")


def kind(path):
    s = path.lstat()
    require(not stat.S_ISLNK(s.st_mode) and not getattr(s, "st_file_attributes", 0) & 1024,
            f"Links/reparse points not supported: {path}")
    if stat.S_ISDIR(s.st_mode):
        return "dir"
    require(stat.S_ISREG(s.st_mode) and s.st_nlink == 1, f"Not a single regular file: {path}")
    return "file"


def checked_path(value, *, new=False):
    p = Path(value)
    require(p.is_absolute() and not str(p).startswith(("\\\\", "//")) and p != Path(p.anchor),
            "Use an absolute local path below a volume root")
    for part in p.parts[1:]:
        name_ok(part)
    for parent in reversed(p.parents):
        require(kind(parent) == "dir", "Invalid parent directory")
    if new:
        require(not os.path.lexists(p), f"Destination already exists: {p}")
        require(not any((d / ".git").exists() or (d / "wp-load.php").exists() for d in p.parents),
                "Destination must be outside Git and existing WordPress roots")
    else:
        kind(p)
    return p


def separate(a, b):
    require(a != b and a not in b.parents and b not in a.parents, "Overlapping paths")


def feed(source, output=None, *, require_table=False):
    digest = hashlib.sha256()
    marker = b"CREATE TABLE "
    tail = b""
    found = False
    for chunk in iter(lambda: source.read(1024 * 1024), b""):
        digest.update(chunk)
        if require_table and not found:
            found = marker in tail + chunk
            tail = chunk[-len(marker):]
        if output is not None:
            output.write(chunk)
    require(not require_table or found, "Dump contains no table definitions")
    return digest.hexdigest()


def tree(source, dest=None):
    """Paths come only from local directory entries, never from a manifest or archive."""
    require(kind(source) == "dir", "Missing WordPress tree")
    for file in ("wp-config.php", "wp-load.php"):
        require(kind(source / file) == "file", f"Missing {file} in root")
    for directory in ("wp-admin", "wp-content", "wp-includes"):
        require(kind(source / directory) == "dir", f"Missing {directory} in root")
    digest = hashlib.sha256()
    counts = {"files": 0, "directories": 0}

    def walk(folder, target):
        if target is not None:
            target.mkdir(mode=0o700)  # Exclusive, including the top-level destination.
        seen = set()
        for item in sorted(folder.iterdir(), key=lambda p: p.name):
            name_ok(item.name)
            key = item.name.casefold()
            require(key not in seen, "Case-colliding paths are not portable")
            seen.add(key)
            entry = kind(item)
            if entry == "dir" and os.name != "nt":
                require(not item.is_mount(), f"Mounted directory not supported: {item}")
            next_target = target / item.name if target is not None else None
            record = [item.relative_to(source).as_posix(), entry]
            if entry == "dir":
                counts["directories"] += 1
                walk(item, next_target)
            else:
                counts["files"] += 1
                with item.open("rb") as reader:
                    if next_target is None:
                        record.append(feed(reader))
                    else:
                        with next_target.open("xb") as writer:
                            record.append(feed(reader, writer))
            digest.update(json.dumps(record, ensure_ascii=True).encode("ascii") + b"\n")

    walk(source, dest)
    return {**counts, "sha256": digest.hexdigest()}


def identifier(name):
    require(re.fullmatch(r"[A-Za-z0-9_]{1,64}", name), "Invalid database identifier")
    return name


class Maria:
    def __init__(self, args):
        self.directory = checked_path(args.bin_dir)
        require(1 <= args.port <= 65535 and re.fullmatch(r"[\w.@-]+", args.user, re.ASCII),
                "Invalid port or user")
        self.port = args.port
        self.options = ["--no-defaults", "--protocol=tcp", "--host=127.0.0.1", f"--port={args.port}",
                        f"--user={args.user}", "--default-character-set=utf8mb4"]
        if args.local_no_tls:
            self.options.append("--skip-ssl")
        self.env = dict(os.environ)
        if "MYSQL_PWD" not in self.env:
            self.env["MYSQL_PWD"] = getpass.getpass("Local MariaDB password: ")

    def run(self, tool, *args, stdin=None, stdout=subprocess.PIPE):
        exe = self.directory / (tool + (".exe" if os.name == "nt" else ""))
        return subprocess.run([exe, *self.options, *args], env=self.env, check=True,
                              stdin=stdin, stdout=stdout).stdout

    def query(self, sql, db=None):
        args = [f"--database={db}"] if db else []
        return self.run("mariadb", "--batch", "--skip-column-names", *args,
                        "--execute=" + sql).decode("utf-8").splitlines()

    def verify_local_port(self):
        require(self.query("SELECT @@port") == [str(self.port)], "Port forwarding/alias not supported")

    def inventory(self, db):
        objects = {}
        for key, table, schema, name in (
            ("tables", "TABLES", "TABLE_SCHEMA", "TABLE_NAME"),
            ("triggers", "TRIGGERS", "TRIGGER_SCHEMA", "TRIGGER_NAME"),
            ("routines", "ROUTINES", "ROUTINE_SCHEMA", "ROUTINE_NAME"),
            ("events", "EVENTS", "EVENT_SCHEMA", "EVENT_NAME"),
        ):
            objects[key] = sorted(self.query(f"SELECT HEX({name}) FROM information_schema.{table} "
                                             f"WHERE {schema}=DATABASE()", db))
        names = [bytes.fromhex(x).decode("utf-8") for x in objects["tables"]]
        require(any(n.endswith("_options") and n[:-7] + "users" in names for n in names),
                "No matching WordPress options/users tables")
        return objects


def snapshot(a):
    require(a.encrypted_storage and a.writers_stopped, "Confirm encrypted storage and stopped writers")
    root, bundle = checked_path(a.root), checked_path(a.bundle, new=True)
    separate(root, bundle)
    db = identifier(a.database)
    require(db.lower() not in SYSTEM, "Not an application database")
    client = Maria(a)
    client.verify_local_port()
    objects = client.inventory(db)
    engines = client.query("SELECT DISTINCT ENGINE FROM information_schema.TABLES WHERE "
                           "TABLE_SCHEMA=DATABASE() AND ENGINE IS NOT NULL", db)
    require(set(engines) <= {"InnoDB", "MyISAM", "Aria"}, "External or unverified table engine")
    charset, collation = client.query("SELECT DEFAULT_CHARACTER_SET_NAME, DEFAULT_COLLATION_NAME "
                                      "FROM information_schema.SCHEMATA WHERE SCHEMA_NAME=DATABASE()", db)[0].split()
    bundle.mkdir(mode=0o700)
    files = tree(root, bundle / "root")
    with (bundle / "wordpress.sql").open("xb") as out:
        client.run("mariadb-dump", "--single-transaction", "--quick", "--routines", "--events",
                   "--triggers", "--hex-blob", "--no-tablespaces", "--dump-history",
                   "--skip-add-drop-table", db, stdout=out)
    with (bundle / "wordpress.sql").open("rb") as inp:
        sql = feed(inp, require_table=True)
        sql_bytes = inp.tell()
    require((bundle / "wordpress.sql").stat().st_size and tree(bundle / "root") == files, "Incomplete copy")
    manifest = {"format": FORMAT, "operator": a.operator, "utc": datetime.now(timezone.utc).isoformat(),
                "source_root": str(root), "source_port": a.port, "source_db": db, "encrypted_storage": True,
                "wordpress_sql_sha256": sql, "wordpress_sql_bytes": sql_bytes, "root": files, "inventory": objects,
                "charset": charset, "collation": collation}
    raw = json.dumps(manifest, ensure_ascii=True, indent=2).encode("ascii")
    with (bundle / "manifest.json").open("xb") as out:
        out.write(raw)
    print("Record separately in a trusted channel: " + hashlib.sha256(raw).hexdigest())


def restore(a):
    require(a.confirmed_isolated_target, "Explicit isolation confirmation required")
    require(re.fullmatch(r"[a-fA-F0-9]{64}", a.manifest_sha256), "Trusted manifest SHA-256 required")
    db = identifier(a.database)
    require(db.endswith("_test"), "Target database name must end in _test")
    bundle, dest = checked_path(a.bundle), checked_path(a.new_root, new=True)
    separate(bundle, dest)
    manifest = bundle / "manifest.json"
    require(kind(manifest) == "file", "Missing manifest")
    raw = manifest.read_bytes()
    require(hashlib.sha256(raw).hexdigest() == a.manifest_sha256.lower(), "Manifest pin mismatch")
    m = json.loads(raw)
    require(m["format"] == FORMAT and m["encrypted_storage"] is True, "Not a local site snapshot")
    require(a.port != m["source_port"] and db.lower() != m["source_db"].lower(), "Source/target collision")
    separate(Path(m["source_root"]), dest)
    charset, collation = identifier(m["charset"]), identifier(m["collation"])
    dump = bundle / "wordpress.sql"
    require(kind(dump) == "file", "Not a regular dump")
    with dump.open("rb") as inp:
        require(dump.stat().st_size == m["wordpress_sql_bytes"]
                and feed(inp, require_table=True) == m["wordpress_sql_sha256"],
                "Database dump size or digest mismatch")
        inp.seek(0)
        client = Maria(a)
        client.verify_local_port()
        require(client.query("SELECT COUNT(*) FROM information_schema.USER_PRIVILEGES WHERE "
                             "PRIVILEGE_TYPE='SHOW DATABASES' AND REPLACE(GRANTEE, CHAR(39), '')=CURRENT_USER()") == ["1"],
                "Target operator needs a direct SHOW DATABASES grant to verify isolation")
        schemas = set(client.query("SHOW DATABASES"))
        require(not schemas - SYSTEM - {"test"} and db not in schemas, "Target instance not empty")
        if "test" in schemas:
            require(not client.query("SHOW FULL TABLES FROM test"), "Non-empty default test schema")
            for table, schema in (("EVENTS", "EVENT_SCHEMA"), ("ROUTINES", "ROUTINE_SCHEMA")):
                require(not client.query(f"SELECT 1 FROM information_schema.{table} WHERE {schema}='test' LIMIT 1"),
                        "Non-empty default test schema")
        require(client.query("SELECT @@GLOBAL.event_scheduler")[0] in {"OFF", "DISABLED"},
                "Disable scheduled events on the isolated target")
        require(tree(bundle / "root") == m["root"], "File tree digest mismatch")
        require(tree(bundle / "root", dest) == m["root"] and tree(dest) == m["root"], "Restored files differ")
        # No IF NOT EXISTS: fail even if another session creates the target after preflight.
        client.query(f"CREATE DATABASE `{db}` CHARACTER SET {charset} COLLATE {collation}")
        client.run("mariadb", "--binary-mode", "--local-infile=0", f"--database={db}", stdin=inp,
                   stdout=subprocess.DEVNULL)
    require(client.inventory(db) == m["inventory"], "Restored DB object inventory differs")
    print(f"Verified {m['root']['files']} files and {len(m['inventory']['tables'])} tables/views. "
          "Root is OFFLINE: review wp-config.php before serving.")


def main():
    os.umask(0o077)
    parser = argparse.ArgumentParser(description=__doc__)
    commands = parser.add_subparsers(dest="action", required=True)
    for action in ("snapshot", "restore"):
        p = commands.add_parser(action)
        for opt in ("bin-dir", "user", "database", "bundle", "operator"):
            p.add_argument("--" + opt, required=True)
        p.add_argument("--port", type=int, required=True)
        p.add_argument("--local-no-tls", action="store_true", help="loopback testing only")
        if action == "snapshot":
            p.add_argument("--root", required=True)
            p.add_argument("--encrypted-storage", action="store_true")
            p.add_argument("--writers-stopped", action="store_true")
        else:
            p.add_argument("--new-root", required=True)
            p.add_argument("--manifest-sha256", required=True)
            p.add_argument("--confirmed-isolated-target", action="store_true")
    args = parser.parse_args()
    require(args.operator.strip(), "Operator required")
    (snapshot if args.action == "snapshot" else restore)(args)


if __name__ == "__main__":
    try:
        main()
    except (OSError, ValueError, KeyError, subprocess.CalledProcessError) as error:
        sys.exit(f"Refused or incomplete: {error}")
