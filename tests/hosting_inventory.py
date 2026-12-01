"""Operator-level backup and segregation tests with disposable SQLite data.

The fixture checks Python file handling. An actual admitted Docker runtime is a
separate integration check.
"""

import contextlib
import importlib.util
import io
import json
from pathlib import Path
import shutil
import sqlite3
import tempfile
import unittest
from unittest.mock import patch


SCRIPT = Path(__file__).resolve().parents[1] / 'deploy' / 'hosting' / 'chrono_hosting.py'
SPEC = importlib.util.spec_from_file_location('chrono_hosting', SCRIPT)
HOSTING = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(HOSTING)


def private_text(path, contents):
    path.write_text(contents, encoding='utf-8')
    path.chmod(0o600)


class HostingTests(unittest.TestCase):
    def setUp(self):
        work = tempfile.TemporaryDirectory()
        self.addCleanup(work.cleanup)
        self.root = Path(work.name).resolve()
        self.path = self.root / 'inventory.json'
        self.data = {'release': 'a'*40, 'image': 'chrono:unit', 'image_id': 'sha256:'+'1'*64,
                     'backup_max_age_hours': 24, 'companies': {}}
        for number, name in enumerate(('company-a', 'company-b'), 1):
            config = {'origin': f'https://{name}.example', 'port': 8500+number,
                      'private_parent': str(self.root / f'private-{name}'),
                      'backup_directory': str(self.root / f'backup-{name}'),
                      'tls_certificate': str(self.root / f'{name}.pem'),
                      'tls_key': str(self.root / f'{name}.key')}
            self.data['companies'][name] = config
            parent = Path(config['private_parent'])
            parent.mkdir(mode=0o700)
            Path(config['backup_directory']).mkdir(mode=0o700)
            # Equal user and instance IDs are intentionally separate across hosts.
            instance = parent / ('chrono-fresh-'+'7'*24)
            instance.mkdir(mode=0o700)
            private_text(instance / 'framework-app-key.env', f'synthetic-{name}')
            private_text(instance / 'setup-closed', 'closed\n')
            private_text(parent / 'terminal.env', f'synthetic-device-{name}')
            for subdir in HOSTING.TRANSIENT_DIRECTORIES:
                (instance / subdir).mkdir(mode=0o700)
                private_text(instance / subdir / 'synthetic', name)
            database = instance / 'application.sqlite'
            with sqlite3.connect(database) as db:
                db.execute('CREATE TABLE users(id INTEGER PRIMARY KEY, label TEXT)')
                db.execute('INSERT INTO users VALUES (1, ?)', [name])
            database.chmod(0o600)
        self.save_inventory()
        fixtures = [patch.object(HOSTING.Deployment, 'verify_image'), patch.object(HOSTING.Deployment, 'stopped'),
                    patch.object(HOSTING.Deployment, 'check_database', side_effect=self.check_database)]
        for fixture in fixtures:
            fixture.start()
            self.addCleanup(fixture.stop)

    def save_inventory(self):
        private_text(self.path, json.dumps(self.data))

    def check_database(self, parent, instance, restore=False):
        with sqlite3.connect(f'{parent / instance / "application.sqlite"}') as db:
            self.assertEqual(db.execute('PRAGMA quick_check').fetchall(), [('ok',)])

    def operation(self, slug):
        return HOSTING.Deployment(HOSTING.inventory(self.path), slug)

    def backup(self, deployment):
        output = io.StringIO()
        with contextlib.redirect_stdout(output):
            deployment.backup()
        return output.getvalue().strip()

    def label(self, deployment):
        with sqlite3.connect(deployment.parent / deployment.instance_at() / 'application.sqlite') as db:
            return db.execute('SELECT label FROM users WHERE id=1').fetchone()[0]

    def test_isolated_backup_and_restore_with_reset_sessions(self):
        a, b = map(self.operation, ('company-a', 'company-b'))
        backup_id = self.backup(a)
        self.assertEqual(list((a.backups / backup_id / 'payload' / a.instance_at() / 'sessions').iterdir()), [])
        with sqlite3.connect(a.parent / a.instance_at() / 'application.sqlite') as db:
            db.execute("UPDATE users SET label='After backup' WHERE id=1")
        before_b = HOSTING.tree_entries(b.parent)
        with contextlib.redirect_stdout(io.StringIO()):
            a.restore(backup_id)
        self.assertEqual(self.label(a), 'company-a')
        self.assertEqual(self.label(b), 'company-b')
        self.assertEqual(HOSTING.tree_entries(b.parent), before_b)
        self.assertEqual(list((a.parent / a.instance_at() / 'sessions').iterdir()), [])
        self.assertEqual((a.parent / a.instance_at() / 'framework-app-key.env').read_text(), 'synthetic-company-a')
        self.assertEqual(len(list(a.parent.parent.glob(a.parent.name+'.before-restore-*'))), 1)

    def test_misrouted_and_modified_backups_refused(self):
        a, b = map(self.operation, ('company-a', 'company-b'))
        backup_id = self.backup(a)
        shutil.copytree(a.backups / backup_id, b.backups / backup_id)
        with self.assertRaisesRegex(HOSTING.Refused, 'does not match'):
            b.restore(backup_id)
        (a.backups / backup_id / 'payload' / 'terminal.env').write_text('changed')
        with self.assertRaisesRegex(HOSTING.Refused, 'changed or are incomplete'):
            a.restore(backup_id)
        self.assertEqual(self.label(a), 'company-a')
        self.assertEqual(self.label(b), 'company-b')

    def test_shared_directories_hostnames_and_keys_refused(self):
        a, b = self.data['companies'].values()
        for key in ('private_parent', 'backup_directory', 'tls_key', 'origin', 'port'):
            with self.subTest(key=key):
                original, b[key] = b[key], a[key]
                self.save_inventory()
                with self.assertRaises(HOSTING.Refused):
                    HOSTING.inventory(self.path)
                b[key] = original

    def test_link_inside_source_tree_refused(self):
        a = self.operation('company-a')
        (a.parent / a.instance_at() / 'alias').symlink_to(self.path)
        with self.assertRaises(HOSTING.Refused):
            self.backup(a)
        self.assertEqual(list(a.backups.iterdir()), [])


if __name__ == '__main__':
    unittest.main()
