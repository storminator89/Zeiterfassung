#!/usr/bin/env python3
"""Private single-host operator commands for separately hosted Chrono installations."""

import argparse
import contextlib
import datetime as dt
import fcntl
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import stat
import subprocess
import sys
import tempfile
from urllib.parse import urlsplit

ROOT = Path(__file__).resolve().parents[2]
DEPLOY = ROOT / 'deploy' / 'hosting'
MOUNT = '/var/lib/chrono-laravel'
INSTANCE = re.compile(r'chrono-fresh-[a-f0-9]{24}')
COMPANY = re.compile(r'[a-z][a-z0-9-]{0,28}[a-z0-9]')
TRANSIENT_DIRECTORIES = ('sessions', 'cache', 'locks', 'compiled')
BACKUP_ID = re.compile(r'\d{8}T\d{6}Z-[a-f0-9]{8}')
UTC = dt.timezone.utc


class Refused(Exception):
    pass


def require(condition, message):
    if not condition:
        raise Refused(message)


def unique_object(items):
    result = {}
    for key, value in items:
        require(key not in result, 'Duplicate JSON field.')
        result[key] = value
    return result


def read_json(path):
    return json.loads(path.read_text(encoding='utf-8'), object_pairs_hook=unique_object)


def path_for(value):
    require(isinstance(value, str) and re.fullmatch(r'/[A-Za-z0-9._/-]+', value),
            'Inventory paths must be simple absolute Linux paths.')
    path = Path(value)
    require(str(path) == value and path.resolve() == path, 'Noncanonical or symlinked inventory path.')
    return path


def within(child, parent):
    return child == parent or parent in child.parents


def apart(first, second):
    return not within(first, second) and not within(second, first)


def owned(path, *, directory=False, modes=None):
    info = path.lstat()
    require(path.resolve() == path and info.st_uid == os.geteuid(), 'Private path owner or identity mismatch.')
    require(stat.S_ISDIR(info.st_mode) if directory else stat.S_ISREG(info.st_mode) and info.st_nlink == 1,
            'Private path must be a real directory or single-link regular file.')
    require(stat.S_IMODE(info.st_mode) in (modes or ({0o700} if directory else {0o400, 0o600})),
            'Private path permissions are not owner-only.')
    return info


def origin_parts(origin):
    require(isinstance(origin, str) and re.fullmatch(r'https://[a-z0-9.-]+(?::[1-9][0-9]{0,4})?', origin),
            'A canonical HTTPS root origin is required.')
    parts = urlsplit(origin)
    port = parts.port or 443
    host = parts.hostname
    require(host is not None and all(re.fullmatch(r'[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?', label)
                                     for label in host.split('.')) and parts.port != 443,
            'Invalid origin hostname or explicit default port.')
    return host, port


def inventory(path):
    owned(path)
    require(apart(path, ROOT), 'Keep the private inventory outside the checkout.')
    data = read_json(path)
    require(isinstance(data, dict) and set(data) == {'release', 'image', 'image_id', 'backup_max_age_hours', 'companies'},
            'Invalid inventory fields.')
    require(re.fullmatch(r'[a-f0-9]{40}', data['release']) is not None and
            re.fullmatch(r'sha256:[a-f0-9]{64}', data['image_id']) is not None and
            re.fullmatch(r'[a-z0-9][a-z0-9/_.:@-]{1,250}', data['image']) is not None,
            'Select one release commit and a locally available, pinned image.')
    require(type(data['backup_max_age_hours']) is int and 1 <= data['backup_max_age_hours'] <= 8760,
            'Invalid backup age threshold.')
    companies = data['companies']
    require(isinstance(companies, dict) and companies, 'At least one company is required.')
    paths, origins, keys, ports = [], set(), set(), set()
    for slug, company in companies.items():
        require(COMPANY.fullmatch(slug) and isinstance(company, dict) and set(company) == {
            'origin', 'port', 'private_parent', 'backup_directory', 'tls_certificate', 'tls_key'
        }, 'Invalid company or company fields.')
        host, _ = origin_parts(company['origin'])
        port = company['port']
        require(type(port) is int and 1024 <= port <= 65535 and port not in ports and host not in origins,
                'Each company needs its own hostname and unprivileged loopback port.')
        ports.add(port)
        origins.add(host)
        storage = [path_for(company[key]) for key in ('private_parent', 'backup_directory')]
        for entry in storage:
            require(apart(entry, ROOT) and apart(entry, path) and all(apart(entry, other) for other in paths),
                    'Private and backup directories for all companies must be disjoint and outside the checkout.')
            paths.append(entry)
        key = path_for(company['tls_key'])
        require(key not in keys, 'Assign a separate TLS key to each company.')
        keys.add(key)
        path_for(company['tls_certificate'])
    for company in companies.values():
        for name in ('tls_certificate', 'tls_key'):
            path = Path(company[name])
            require(apart(path, ROOT) and all(apart(path, storage) for storage in paths),
                    'Keep TLS files separate from the checkout and application backup data.')
    return data


def run(args, *, environment=None, interactive=False, failure='Operator command failed.'):
    process = subprocess.run(args, env=environment, check=False,
                             capture_output=not interactive, text=not interactive)
    require(process.returncode == 0, failure)
    return process.stdout if not interactive else ''


class Deployment:
    def __init__(self, data, slug):
        self.release = data['release']
        self.image = data['image']
        self.image_id = data['image_id']
        self.maximum_hours = data['backup_max_age_hours']
        self.slug = slug
        self.project = 'chrono-hosted-' + slug
        self.company = data['companies'][slug]
        self.parent = Path(self.company['private_parent'])
        self.backups = Path(self.company['backup_directory'])

    def verify_image(self):
        raw = run(['docker', 'image', 'inspect', '--format',
                   '{{.Id}} {{if .Config.Labels}}{{index .Config.Labels "org.opencontainers.image.revision"}}{{end}}', self.image],
                  failure='The pinned release image is unavailable.')
        require(raw.strip() == f'{self.image_id} {self.release}', 'The image does not match the pinned release.')

    def verify_paths(self):
        owned(self.parent, directory=True)
        owned(Path(self.company['tls_key']))
        certificate = Path(self.company['tls_certificate'])
        require(certificate.resolve() == certificate and certificate.is_file(), 'TLS certificate file is missing.')

    def instance_at(self, parent=None):
        parent = parent or self.parent
        owned(parent, directory=True)
        directories = [item for item in parent.iterdir() if INSTANCE.fullmatch(item.name)]
        require(len(directories) == 1, 'Expected exactly one prepared instance for this company.')
        instance = directories[0]
        owned(instance, directory=True)
        return instance.name

    def environment(self, instance=None, parent=None):
        env = {key: value for key, value in os.environ.items()
               if not key.startswith(('CHRONO_', 'COMPOSE_'))}
        env.update(CHRONO_PROJECT_NAME=self.project, CHRONO_LARAVEL_UID=str(os.geteuid()),
                   CHRONO_LARAVEL_GID=str(os.getegid()), CHRONO_LARAVEL_PRIVATE_PARENT=str(parent or self.parent),
                   CHRONO_LARAVEL_IMAGE=self.image_id, CHRONO_LARAVEL_INSTANCE=instance or 'unprepared',
                   CHRONO_LARAVEL_ORIGIN=self.company['origin'], CHRONO_LARAVEL_HTTPS_PORT=str(self.company['port']),
                   CHRONO_LARAVEL_TLS_CERTIFICATE=self.company['tls_certificate'],
                   CHRONO_LARAVEL_TLS_PRIVATE_KEY=self.company['tls_key'])
        return env

    def compose(self, arguments, *, operator=False, instance=None, parent=None, interactive=False):
        files = ['-f', str(ROOT / 'deploy/laravel/compose.yaml')] if operator else [
            '-f', str(ROOT / 'compose.https.yaml'), '-f', str(DEPLOY / 'compose.yaml')]
        return run(['docker', 'compose', '--env-file', '/dev/null', '-p', self.project, *files, *arguments],
                   environment=self.environment(instance, parent), interactive=interactive,
                   failure='Compose did not confirm the requested operation. Inspect private installation state.')

    def same_project(self):
        containers = run(['docker', 'ps', '-aq', '--filter', 'label=com.docker.compose.project='+self.project]).split()
        for container in containers:
            sources = json.loads(run(['docker', 'container', 'inspect', '--format', '{{json .Mounts}}', container]))
            require(any(source.get('Source') == str(self.parent) and source.get('Destination') == MOUNT
                        for source in sources), 'This Compose project is already bound to a different directory.')

    def stopped(self):
        self.same_project()
        consumers = run(['docker', 'ps', '-q']).split()
        for container in consumers:
            mounts = json.loads(run(['docker', 'container', 'inspect', '--format', '{{json .Mounts}}', container]))
            require(all(apart(self.parent, Path(mount['Source'])) for mount in mounts if mount.get('Type') == 'bind'),
                    'A running container still has access to the private directory.')

    def operator(self, cmd, *, interactive=False):
        return self.compose(['run', '--rm', 'operator', *cmd], operator=True, interactive=interactive)

    def prepare(self):
        self.verify_image()
        self.stopped()
        require(self.parent.parent.is_dir(), 'Provision the private directory parent first.')
        self.parent.mkdir(mode=0o700)
        result = self.operator(['chrono:prepare-fresh', '--private-parent='+MOUNT, '--new-only', '--vacation-workflow-v7'])
        prepared = json.loads(result, object_pairs_hook=unique_object)
        instance = self.instance_at()
        require(prepared['directory'] == f'{MOUNT}/{instance}', 'Preparation returned an unexpected instance.')
        self.operator(['chrono:application-key', f'--instance={MOUNT}/{instance}', '--new-only', '--stopped'])
        self.compose(['run', '--rm', '--entrypoint', 'php', '-v',
                      str(ROOT / 'deploy/laravel/prepare-terminal.php')+':/run/prepare-terminal.php:ro',
                      'operator', '/run/prepare-terminal.php', f'{MOUNT}/{instance}'], operator=True)
        print('Private instance prepared. Complete first-admin setup before starting HTTPS.')

    def first_admin(self):
        self.verify_image()
        self.stopped()
        instance = self.instance_at()
        self.operator(['chrono:first-admin', f'--instance={MOUNT}/{instance}', '--new-only', '--stopped'], interactive=True)

    def check_database(self, parent, instance, restore=False):
        mode = '--rebind-staged' if restore else '--verify'
        self.compose(['run', '--rm', '--entrypoint', 'php', '-v', str(DEPLOY / 'recover.php')+':/run/hosting-recover.php:ro',
                      'operator', '/run/hosting-recover.php', instance, mode], operator=True, parent=parent)

    def start(self):
        self.verify_image()
        self.verify_paths()
        self.same_project()
        instance = self.instance_at()
        owned(self.parent / instance / 'setup-closed')
        self.compose(['up', '-d', '--force-recreate', '--no-build', '--pull', 'never', '--wait', '--wait-timeout', '30', '--scale', 'web=1', 'web'], instance=instance)
        self.compose(['exec', '-T', 'web', 'php', 'artisan', 'view:clear'], instance=instance)
        print('HTTPS service started. Confirm normal sign-in before accepting bookings.')

    def stop(self):
        self.same_project()
        instance = self.instance_at()
        self.compose(['stop', 'web'], instance=instance)
        self.stopped()
        print('HTTPS service stopped.')

    def identity(self, instance):
        return {'company': self.slug, 'origin': self.company['origin'], 'instance': instance,
                'release': self.release, 'image_id': self.image_id}

    def backup(self):
        self.verify_image()
        self.stopped()
        owned(self.backups, directory=True)
        instance = self.instance_at()
        self.check_database(self.parent, instance)
        backup_id = dt.datetime.now(UTC).strftime('%Y%m%dT%H%M%SZ')+'-'+os.urandom(4).hex()
        with tempfile.TemporaryDirectory(prefix='.backup-', dir=self.backups) as name:
            path = Path(name)
            payload = path / 'payload'
            payload.mkdir(mode=0o700)
            source = self.parent / instance
            entries = {}
            copy_tree(source, payload / instance, entries, instance, empty_directories=TRANSIENT_DIRECTORIES)
            copy_file(self.parent / 'terminal.env', payload / 'terminal.env', entries, 'terminal.env')
            sync_directory(payload)
            self.stopped()
            require(tree_entries(payload) == entries, 'Backup verification failed.')
            manifest = {'format': 1, **self.identity(instance), 'saved_at': dt.datetime.now(UTC).isoformat(),
                        'entries': entries}
            write_json(path / 'manifest.json', manifest)
            destination = self.backups / backup_id
            require(not destination.exists(), 'Backup identifier collision.')
            path.rename(destination)
            sync_directory(self.backups)
        print(backup_id)

    def verified_backup(self, backup_id):
        require(BACKUP_ID.fullmatch(backup_id), 'Select the backup identifier for this company.')
        owned(self.backups, directory=True)
        backup = self.backups / backup_id
        manifest = backup_manifest(backup)
        instance = manifest['instance']
        require(INSTANCE.fullmatch(instance) and all(manifest[key] == value for key, value in self.identity(instance).items()),
                'Backup does not match this company, origin or release.')
        payload = backup / 'payload'
        owned(payload, directory=True)
        require(set(item.name for item in payload.iterdir()) == {instance, 'terminal.env'}
                and tree_entries(payload) == manifest['entries'], 'Backup contents have changed or are incomplete.')
        return backup, manifest

    def upgrade(self, backup_id, resume, command):
        self.verify_image()
        self.stopped()
        backup, manifest = self.verified_backup(backup_id)
        instance = self.instance_at()
        require(manifest['instance'] == instance, 'Upgrade requires the backup of this instance.')
        mount = '/run/chrono-hosting-backup'
        options = ['--resume'] if resume else []
        self.compose(['run', '--rm', '-v', str(backup)+':'+mount+':ro', 'operator',
                      command, '--offline', f'--instance={MOUNT}/{instance}',
                      f'--backup={mount}/payload/{instance}/application.sqlite', *options], operator=True)
        self.check_database(self.parent, instance)
        print('Upgraded database verified. Start the HTTPS service explicitly.')

    def restore(self, backup_id):
        self.verify_image()
        self.stopped()
        backup, manifest = self.verified_backup(backup_id)
        instance = manifest['instance']
        if self.parent.exists():
            require(self.instance_at() == instance, 'Backup cannot replace a different instance.')
        payload = backup / 'payload'
        stage = Path(tempfile.mkdtemp(prefix='.chrono-restore-', dir=self.parent.parent))
        try:
            entries = {}
            copy_tree(payload / instance, stage / instance, entries, instance)
            copy_file(payload / 'terminal.env', stage / 'terminal.env', entries, 'terminal.env')
            require(entries == manifest['entries'], 'Backup changed during staging.')
            # Old sessions, caches and interrupted locks must never return.
            for name in TRANSIENT_DIRECTORIES:
                directory = stage / instance / name
                owned(directory, directory=True)
                shutil.rmtree(directory)
                directory.mkdir(mode=0o700)
            self.check_database(stage, instance, restore=True)
            self.check_database(stage, instance)
            sync_directory(stage / instance)
            sync_directory(stage)
            self.stopped()
            archive = self.parent.with_name(self.parent.name+'.before-restore-'+os.urandom(6).hex())
            if self.parent.exists():
                require(not archive.exists(), 'Restore archive path collision.')
                self.parent.rename(archive)
            # A crash between renames leaves no active parent. The prior directory remains private.
            stage.rename(self.parent)
            sync_directory(self.parent.parent)
            self.check_database(self.parent, instance)
        finally:
            if stage.exists():
                shutil.rmtree(stage)
        print('Private restore verified. The service remains stopped. Review post-backup access changes before starting.')

    def status(self):
        result = {'company': self.slug, 'expected_release': self.release, 'running_release': None,
                  'reachability': 'unavailable', 'backup': 'missing', 'backup_id': None, 'backup_at': None}
        try:
            self.same_project()
            instance = self.instance_at()
            container = self.compose(['ps', '-q', '--status', 'running', 'web'], instance=instance).strip()
            if re.fullmatch(r'[a-f0-9]{12,64}', container):
                raw = run(['docker', 'container', 'inspect', '--format',
                           '{{.Image}} {{if .Config.Labels}}{{index .Config.Labels "org.opencontainers.image.revision"}}{{end}}', container]).strip()
                image_id, _, revision = raw.partition(' ')
                result['running_release'] = revision if re.fullmatch(r'[a-f0-9]{40}', revision) else None
                if image_id != self.image_id or revision != self.release:
                    result['reachability'] = 'release_mismatch'
                else:
                    host, port = origin_parts(self.company['origin'])
                    code = run(['curl', '--noproxy', '*', '--silent', '--output', '/dev/null', '--max-time', '5',
                                '--write-out', '%{http_code}', '--connect-to',
                                f'{host}:{port}:127.0.0.1:{self.company["port"]}', self.company['origin']+'/up'])
                    result['reachability'] = 'https_ok' if code == '200' else 'http_error'
        except (OSError, ValueError, Refused):
            pass
        try:
            owned(self.backups, directory=True)
            backups = sorted((entry for entry in self.backups.iterdir() if BACKUP_ID.fullmatch(entry.name)), reverse=True)
            if backups:
                latest = backups[0]
                manifest = backup_manifest(latest)
                require(manifest['company'] == self.slug and manifest['origin'] == self.company['origin']
                        and (not self.parent.exists() or manifest['instance'] == self.instance_at()), 'Wrong backup identity.')
                saved_at = dt.datetime.fromisoformat(manifest['saved_at'])
                age = dt.datetime.now(UTC) - saved_at
                require(age >= dt.timedelta(), 'Backup timestamp is in the future.')
                result.update(backup='recent' if age <= dt.timedelta(hours=self.maximum_hours) else 'stale',
                              backup_id=latest.name, backup_at=saved_at.isoformat())
        except FileNotFoundError:
            pass
        except (OSError, TypeError, ValueError, Refused):
            result['backup'] = 'unconfirmed'
        return result


def sync_directory(path):
    fd = os.open(path, os.O_DIRECTORY | os.O_RDONLY | os.O_NOFOLLOW)
    try:
        os.fsync(fd)
    finally:
        os.close(fd)


def file_record(path):
    info = owned(path)
    with path.open('rb') as handle:
        digest = hashlib.file_digest(handle, 'sha256').hexdigest()
    return {'size': info.st_size, 'mode': stat.S_IMODE(info.st_mode), 'sha256': digest}


def copy_file(source, destination, entries, relative):
    expected = file_record(source)
    with source.open('rb') as input_file, open_new_private(destination, 'wb') as output_file:
        shutil.copyfileobj(input_file, output_file)
        os.fchmod(output_file.fileno(), expected['mode'])
        output_file.flush()
        os.fsync(output_file.fileno())
    require(file_record(destination) == expected, 'Private copy verification failed.')
    entries[relative] = expected


def copy_tree(source, destination, entries, prefix, *, empty_directories=()):
    owned(source, directory=True)
    destination.mkdir(mode=0o700)
    entries[prefix] = {'directory': True}
    for child in sorted(source.iterdir()):
        dest = destination / child.name
        relative = prefix+'/'+child.name
        if child.name in empty_directories:
            # Runtime stores are not business data. Keep only the directory so
            # a recovery never resurrects old sessions, locks or compiled views.
            owned(child, directory=True)
            dest.mkdir(mode=0o700)
            sync_directory(dest)
            entries[relative] = {'directory': True}
        elif stat.S_ISDIR(child.lstat().st_mode):
            copy_tree(child, dest, entries, relative)
        else:
            copy_file(child, dest, entries, relative)
    sync_directory(destination)


def tree_entries(path):
    owned(path, directory=True)
    entries = {}
    for child in path.iterdir():
        if stat.S_ISDIR(child.lstat().st_mode):
            entries[child.name] = {'directory': True}
            entries.update({child.name+'/'+name: val for name, val in tree_entries(child).items()})
        else:
            entries[child.name] = file_record(child)
    return entries


def open_new_private(path, mode, **kwargs):
    fd = os.open(path, os.O_CREAT | os.O_EXCL | os.O_WRONLY | os.O_NOFOLLOW, 0o600)
    return os.fdopen(fd, mode, **kwargs)


def write_json(path, data):
    with open_new_private(path, 'w', encoding='utf-8') as handle:
        json.dump(data, handle, sort_keys=True)
        handle.write('\n')
        handle.flush()
        os.fsync(handle.fileno())
    sync_directory(path.parent)


def backup_manifest(path):
    owned(path, directory=True)
    manifest_path = path / 'manifest.json'
    owned(manifest_path)
    manifest = read_json(manifest_path)
    require(isinstance(manifest, dict) and set(manifest) == {'format', 'company', 'origin', 'instance',
            'release', 'image_id', 'saved_at', 'entries'} and manifest['format'] == 1, 'Unrecognized backup manifest.')
    return manifest


@contextlib.contextmanager
def operator_lock(path):
    flags = os.O_RDWR | os.O_CREAT | os.O_NOFOLLOW
    descriptor = os.open(path, flags, 0o600)
    try:
        owned(path)
        fcntl.flock(descriptor, fcntl.LOCK_EX | fcntl.LOCK_NB)
        yield
    finally:
        os.close(descriptor)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--inventory', required=True)
    commands = parser.add_subparsers(dest='operation', required=True)
    commands.add_parser('status')
    upgrades = {
        'upgrade-planning': 'chrono:vacation-planning-v8',
        'upgrade-contract': 'chrono:contract-account-v9',
        'upgrade-contract-balance': 'chrono:contract-balance-v10',
    }
    for name in ('prepare', 'first-admin', 'start', 'stop', 'backup', 'restore', *upgrades):
        command = commands.add_parser(name)
        command.add_argument('company')
        if name == 'restore' or name in upgrades:
            command.add_argument('backup_id')
        if name in upgrades:
            command.add_argument('--resume', action='store_true', help='Resume the same interrupted upgrade after inspecting the private fence.')
        if name in ('backup', 'restore') or name in upgrades:
            command.add_argument('--stopped', required=True, action='store_true',
                                 help='Confirm that all runtime consumers are independently stopped and drained.')
    args = parser.parse_args()
    os.umask(0o077)
    try:
        require(os.geteuid() > 0, 'Use the non-root operator account which owns the instance files.')
        path = path_for(str(Path(args.inventory).absolute()))
        data = inventory(path)
        if args.operation == 'status':
            print(json.dumps([Deployment(data, slug).status() for slug in sorted(data['companies'])], indent=2))
            return 0
        require(args.company in data['companies'], 'Unknown company.')
        deployment = Deployment(data, args.company)
        lock = deployment.parent.with_name(deployment.parent.name+'.hosting.lock')
        with operator_lock(lock):
            if args.operation == 'restore':
                deployment.restore(args.backup_id)
            elif args.operation in upgrades:
                deployment.upgrade(args.backup_id, args.resume, upgrades[args.operation])
            else:
                getattr(deployment, args.operation.replace('-', '_'))()
        return 0
    except Refused as error:
        print(str(error), file=sys.stderr)
    except (OSError, KeyError, TypeError, ValueError, subprocess.SubprocessError):
        print('Hosting operation refused or unconfirmed. Keep an affected instance stopped and inspect private state.', file=sys.stderr)
    return 1


if __name__ == '__main__':
    raise SystemExit(main())
