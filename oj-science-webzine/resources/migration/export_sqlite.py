#!/usr/bin/env python3
"""Read a stopped rc.8 private store into a versioned import file; never modifies it."""
import argparse
import json
import os
from pathlib import Path
import re
import sqlite3

TABLES = {
    'ojwz_issue_state': ['scope_id', 'issue_key', 'token', 'state_json'],
    'ojwz_issue_revision': ['scope_id', 'issue_key', 'rev', 'digest', 'revision_json'],
    'ojwz_suggestion': ['receipt', 'scope_id', 'actor_id', 'issue_key', 'topic_key', 'topic', 'category', 'day_key', 'created_at', 'withdrawn'],
    'webzine_feed_preferences': ['school', 'choices'],
    'webzine_feed_health': ['school', 'source', 'checked', 'status', 'items'],
    'webzine_feed_items': ['school', 'issue', 'event', 'digest', 'observed', 'payload'],
    'webzine_pulse_slots': ['school', 'slot', 'state', 'reason', 'attempts', 'touched'],
    'webzine_working_drafts': ['school', 'issue', 'digest', 'state', 'created', 'payload'],
    'webzine_month_jobs': ['school', 'issue', 'kind', 'ran_at'],
}


def export(directory: Path, output: Path) -> dict:
    if directory.is_symlink() or not directory.is_dir():
        raise ValueError('legacy directory must be a real directory')
    database = directory / 'issues.sqlite'
    if database.is_symlink() or not database.is_file():
        raise ValueError('issues.sqlite is missing or a symbolic link')
    tables = {}
    with sqlite3.connect(database.resolve().as_uri() + '?mode=ro', uri=True) as connection:
        connection.row_factory = sqlite3.Row
        connection.execute('BEGIN')
        if connection.execute('PRAGMA quick_check').fetchone()[0] != 'ok':
            raise ValueError('SQLite integrity check failed')
        present = {row[0] for row in connection.execute("SELECT name FROM sqlite_master WHERE type='table'")}
        for name, columns in TABLES.items():
            if name not in present:
                tables[name] = []
                continue
            projection = ','.join('"' + column + '"' for column in columns)
            if name == 'webzine_feed_items':
                projection = 'rowid AS id,' + projection
            tables[name] = [dict(row) for row in connection.execute(f'SELECT {projection} FROM "{name}" ORDER BY rowid')]
        connection.rollback()
    tables['webzine_job_inputs'] = []
    tables['webzine_job_receipts'] = []
    for path in sorted(directory.iterdir()):
        job = re.fullmatch(r'job-(20\d{2}-(?:0[1-9]|1[0-2]))\.json', path.name)
        receipt = re.fullmatch(r'receipt-([a-f0-9]{64})\.json', path.name)
        if not job and not receipt:
            continue
        if path.is_symlink() or not path.is_file() or path.stat().st_size > 32768:
            raise ValueError('unsafe or oversized job/receipt file: ' + path.name)
        raw = path.read_bytes().decode('utf-8')
        value = json.loads(raw)
        if not isinstance(value, (dict, list)):
            raise ValueError('invalid job/receipt JSON: ' + path.name)
        created = int(path.stat().st_mtime)
        if job:
            tables['webzine_job_inputs'].append({'issue': job[1], 'payload': raw, 'created': created})
        else:
            ready = isinstance(value, dict) and type(value.get('revision')) is int and isinstance(value.get('hash'), str) and re.fullmatch(r'[a-f0-9]{64}', value['hash'])
            if not ready and value != {'status': 'started'}:
                raise ValueError('uncertain receipt needs reconciliation: ' + path.name)
            tables['webzine_job_receipts'].append({'receipt': receipt[1], 'state': 'ready' if ready else 'started', 'payload': raw, 'created': created})
    if sum(map(len, tables.values())) > 100000:
        raise ValueError('export exceeds 100000-row import limit')
    result = {'format': 'oj-webzine-sqlite-export', 'version': 1, 'tables': tables}
    encoded = json.dumps(result, ensure_ascii=False, separators=(',', ':')).encode('utf-8')
    if len(encoded) > 67108864:
        raise ValueError('export exceeds 64 MiB import limit')
    # Refuse replacement; the file contains private drafts and student suggestions.
    descriptor = os.open(output, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
    with os.fdopen(descriptor, 'wb') as stream:
        stream.write(encoded)
    return {'tables': {name: len(rows) for name, rows in tables.items()}, 'bytes': len(encoded)}


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('legacy_directory', type=Path)
    parser.add_argument('output_json', type=Path)
    args = parser.parse_args()
    print(json.dumps(export(args.legacy_directory, args.output_json), ensure_ascii=False))
