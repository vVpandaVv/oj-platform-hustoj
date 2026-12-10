"""Build a disposable legacy SQLite/file store from a synthetic native DB snapshot."""
import json
import os
from pathlib import Path
import sqlite3
import sys

source = json.loads(Path(sys.argv[1]).read_text(encoding='utf-8'))
directory = Path(sys.argv[2])
directory.mkdir()
with sqlite3.connect(directory / 'issues.sqlite') as connection:
    for name, rows in source['tables'].items():
        if name in ('webzine_job_inputs', 'webzine_job_receipts'):
            for row in rows:
                file = directory / (('job-' + row['issue']) if name == 'webzine_job_inputs' else ('receipt-' + row['receipt']))
                file = file.with_suffix('.json')
                file.write_bytes(row['payload'].encode('utf-8'))
                os.utime(file, (int(row['created']), int(row['created'])))
            continue
        if not rows:
            continue
        columns = [column for column in rows[0] if column != 'id' or name != 'webzine_feed_items']
        connection.execute(f'CREATE TABLE "{name}" (' + ','.join(f'"{column}" TEXT NOT NULL' for column in columns) + ')')
        if name == 'webzine_feed_items':
            columns = ['rowid'] + columns
        for row in rows:
            values = [row['id'] if column == 'rowid' else row[column] for column in columns]
            connection.execute(f'INSERT INTO "{name}" (' + ','.join(f'"{column}"' for column in columns) + ') VALUES (' + ','.join('?' for _ in columns) + ')', values)
