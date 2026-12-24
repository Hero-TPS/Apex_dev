# .github/scripts/check_upload.py
"""Checks, after the FTP deploy, that every file on the server has the same size as in the repo.

The host sometimes stalls for 3-4 seconds during an upload and leaves an empty or cut-off file, while still
reporting success. The deploy action trusts that report and never sends the file again, so this script asks the
server for the size of every deployed file, sends the wrong ones again, and fails the run if any stay wrong.
The deploy action's own record of what it uploaded is checked too: when that ends up empty, the next deploy
sends every file again, and each stall in that long run can empty another file.

With --before (run ahead of the deploy) it only removes empty images. The host can refuse to overwrite those,
which would stop the deploy action.

Used by: .github/workflows/deploy-to-dev.yml
Settings (environment): FTP_SERVER, FTP_USERNAME, FTP_PASSWORD, FTP_SERVER_DIR
"""
import ftplib
import os
import subprocess
import sys
import time

TRIES = 5
# Written by the deploy action, both here and on the server
STATE_FILE = '.ftp-deploy-sync-state.json'
# The host compresses images after they are uploaded, so for these only a missing or empty file is wrong
IMAGES = ('.png', '.jpg', '.jpeg', '.gif', '.webp')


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


def remove_empty_images():
    server = Server()
    for name in deployed_files():
        if name.lower().endswith(IMAGES) and server.size(name) == 0:
            server.delete(name)
            print(f'Removed empty image: {name}')
    server.close()


def main():
    server = Server()
    names = list(deployed_files())
    if os.path.exists(STATE_FILE):
        names.append(STATE_FILE)
    wrong = []
    for name in names:
        size = server.size(name)
        if not is_right(name, size):
            print(f'Wrong on the server: {name} ({"missing" if size is None else size}, should be {os.path.getsize(name)} bytes)')
            wrong.append(name)
    print(f'Checked {len(names)} files, {len(wrong)} wrong.')

    still_wrong = []
    for name in wrong:
        for attempt in range(TRIES):
            try:
                server.upload(name)
                if is_right(name, server.size(name)):
                    print(f'Fixed: {name}')
                    break
            except ftplib.error_perm as e:  # refused for this file: carry on with the others
                print(f'Upload refused: {name} ({e})')
            time.sleep(2)
        else:
            still_wrong.append(name)
    server.close()

    if still_wrong:
        for name in still_wrong:
            print(f'::error::Still wrong on the server after {TRIES} tries: {name}')
        sys.exit(1)


if __name__ == '__main__':
    if '--before' in sys.argv:
        remove_empty_images()
    else:
        main()
