# .github/scripts/check_upload.py
"""Checks, after the FTP deploy, that the files it sent have the same size on the server as in the repo.

The host sometimes stalls for 3-4 seconds during an upload and leaves an empty or cut-off file, while still
reporting success. The deploy action trusts that report and never sends the file again, so this script asks the
server for the size of each file that was sent, sends a wrong one again at once, and fails the run if any stay wrong.

Files only break while they are uploaded, so normally only those are checked: the ones that differ from the deploy
action's record on the server (STATE_FILE) as it was before the deploy. Every file is checked when that record was
missing (the action then sends everything), on a run started by hand, and when a run is repeated.
The record itself is checked too, because an empty one makes the next deploy send every file again.

With --before (run ahead of the deploy) it saves that record, and removes empty images if images are going to be
sent. The host can refuse to overwrite those, which would stop the deploy action.

Used by: .github/workflows/deploy-to-dev.yml
Settings (environment): FTP_SERVER, FTP_USERNAME, FTP_PASSWORD, FTP_SERVER_DIR. GitHub sets the others.
"""
import ftplib
import hashlib
import json
import os
import subprocess
import sys
import time

TRIES = 5
# Written by the deploy action, both here and on the server
STATE_FILE = '.ftp-deploy-sync-state.json'
# The host compresses images after they are uploaded, so for these only a missing or empty file is wrong
IMAGES = ('.png', '.jpg', '.jpeg', '.gif', '.webp')

# Where --before keeps the server's record for the check after the deploy
SAVED_RECORD = os.path.join(os.environ.get('RUNNER_TEMP', '/tmp'), 'record-before-deploy.json')


def deployed_files():
    """Files in git that the deploy action uploads: same exclude list as in the workflow."""
    names = subprocess.run(['git', 'ls-files', '-z'], check=True, capture_output=True).stdout.decode().split('\0')
    for name in filter(None, names):
        if any(part.startswith('.git') for part in name.split('/')):
            continue
        if name.endswith('.md') or name == 'config.php':
            continue
        yield name


def is_right(name, size):
    if name.lower().endswith(IMAGES):
        return bool(size)
    return size == os.path.getsize(name)


def changed_files(record_path):
    """Files that differ from the record (name and sha256 of each file sent before), or None when it is unusable."""
    try:
        with open(record_path, encoding='utf-8') as f:
            sent = {item['name']: item.get('hash') for item in json.load(f)['data']}
    except (OSError, ValueError, KeyError, TypeError):
        return None
    changed = []
    for name in deployed_files():
        with open(name, 'rb') as f:
            if hashlib.sha256(f.read()).hexdigest() != sent.get(name):
                changed.append(name)
    return changed


class Server:
    """An FTP connection that is opened again when the host drops it."""

    def __init__(self):
        self.ftp = None

    def connect(self):
        self.close()
        self.ftp = ftplib.FTP(os.environ['FTP_SERVER'], timeout=30)
        self.ftp.login(os.environ['FTP_USERNAME'], os.environ['FTP_PASSWORD'])
        self.ftp.cwd(os.environ['FTP_SERVER_DIR'])
        self.ftp.voidcmd('TYPE I')  # sizes in bytes

    def close(self):
        if self.ftp is not None:
            self.ftp.close()
            self.ftp = None

    def run(self, action):
        for attempt in range(TRIES):
            try:
                if self.ftp is None:
                    self.connect()
                return action(self.ftp)
            except (OSError, EOFError, ftplib.error_temp, ftplib.error_proto):
                self.close()
                if attempt == TRIES - 1:
                    raise
                time.sleep(2 * (attempt + 1))

    def size(self, name):
        """Size on the server, or None when the file is not there."""
        def ask(ftp):
            try:
                return ftp.size(name)
            except ftplib.error_perm as e:
                if str(e).startswith('550'):
                    return None
                raise
        return self.run(ask)

    def upload(self, name):
        def send(ftp):
            with open(name, 'rb') as f:
                ftp.storbinary('STOR ' + name, f)
        try:
            self.run(send)
        except ftplib.error_perm:  # the host refuses to overwrite it: remove it first
            self.delete(name)
            self.run(send)

    def delete(self, name):
        self.run(lambda ftp: ftp.delete(name))


    def download(self, name, path):
        """Saves a file from the server; nothing is saved when it is not there."""
        content = bytearray()

        def fetch(ftp):
            content.clear()
            ftp.retrbinary('RETR ' + name, content.extend)
        try:
            self.run(fetch)
        except ftplib.error_perm:
            return
        with open(path, 'wb') as f:
            f.write(content)


def before_deploy():
    server = Server()
    if os.path.exists(SAVED_RECORD):
        os.remove(SAVED_RECORD)
    server.download(STATE_FILE, SAVED_RECORD)
    changed = changed_files(SAVED_RECORD)
    for name in (deployed_files() if changed is None else changed):
        if name.lower().endswith(IMAGES) and server.size(name) == 0:
            server.delete(name)
            print(f'Removed empty image: {name}')
    server.close()


def send_again(server, name):
    """True when the file is right on the server in the end."""
    for attempt in range(TRIES):
        try:
            server.upload(name)
            if is_right(name, server.size(name)):
                print(f'Fixed: {name}')
                return True
        except ftplib.error_perm as e:  # refused for this file: carry on with the others
            print(f'Upload refused: {name} ({e})')
        time.sleep(1)
    return False


def forget(server, names):
    """Takes files out of the server's record, so the next deploy sends them again."""
    with open(STATE_FILE, encoding='utf-8') as f:
        record = json.load(f)
    record['data'] = [item for item in record['data'] if item['name'] not in names]
    with open(STATE_FILE, 'w', encoding='utf-8') as f:
        json.dump(record, f)
    send_again(server, STATE_FILE)


def main():
    check_all = os.environ.get('GITHUB_EVENT_NAME') == 'workflow_dispatch' or os.environ.get('GITHUB_RUN_ATTEMPT', '1') != '1'
    names = None if check_all else changed_files(SAVED_RECORD)
    which = 'sent' if names is not None else 'all'
    if names is None:
        names = list(deployed_files())
    if os.path.exists(STATE_FILE):
        names.append(STATE_FILE)

    server = Server()
    wrong, still_wrong = 0, []
    for name in names:
        size = server.size(name)
        if is_right(name, size):
            continue
        wrong += 1
        print(f'Wrong on the server: {name} ({"missing" if size is None else size}, should be {os.path.getsize(name)} bytes)')
        if not send_again(server, name):
            still_wrong.append(name)
    print(f'Checked {len(names)} files ({which}), {wrong} wrong.')

    if still_wrong:
        for name in still_wrong:
            print(f'::error::Still wrong on the server after {TRIES} tries: {name}')
        if os.path.exists(STATE_FILE):
            forget(server, still_wrong)
        sys.exit(1)
    server.close()


if __name__ == '__main__':
    if '--before' in sys.argv:
        before_deploy()
    else:
        main()
