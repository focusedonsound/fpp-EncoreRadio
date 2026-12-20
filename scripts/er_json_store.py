#!/usr/bin/env python3
"""Encore Radio - the one safe way for shell/root code to write plugin JSON.

FPP runs Commands (and fpp_install.sh) as root, but the web UI runs as fpp.
A root script that replaces encoreradio.json with a new file leaves it
root:root 0600: the settings page then can't read it, shows blank defaults,
and the next Save writes those blanks over the real settings, license key
included. So every write here hands the file to whoever owns the directory,
goes through a temp file + rename (an interrupted write can never leave a
truncated file), and refuses to build on a file it couldn't parse.

Usage from bash:  python3 er_json_store.py heal <file>
Usage from Python: from er_json_store import update
"""
import contextlib
import fcntl
import json
import os
import sys
import time


def _own(path):
    """Give path to the directory's owner (fpp) and keep it private."""
    if os.geteuid() == 0:
        st = os.stat(os.path.dirname(path))
        os.chown(path, st.st_uid, st.st_gid)
    with contextlib.suppress(PermissionError):
        os.chmod(path, 0o600)


@contextlib.contextmanager
def _locked(path):
    # Same .lock file www/er_config_lock.php flock()s, so shell and web
    # writers are serialized against each other too.
    lock = path + ".lock"
    with open(lock, "a") as fh:
        _own(lock)
        fcntl.flock(fh, fcntl.LOCK_EX)
        yield


def _load(path):
    """Parsed object, or None if missing/damaged."""
    try:
        with open(path, encoding="utf-8") as f:
            data = json.load(f)
    except (FileNotFoundError, ValueError):
        return None
    return data if isinstance(data, dict) else None


def _write(path, data):
    tmp = path + ".tmp"
    with contextlib.suppress(FileNotFoundError):
        os.unlink(tmp)
    with open(os.open(tmp, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600), "w", encoding="utf-8") as f:
        json.dump(data, f, indent=2)
        f.write("\n")
        f.flush()
        os.fsync(f.fileno())
    _own(tmp)
    os.replace(tmp, path)


def _heal(path):
    """Under the lock: fix ownership, and restore a damaged file from .bak."""
    if not os.path.exists(path):
        return "missing"
    _own(path)
    data = _load(path)
    if data is not None:
        if _load(path + ".bak") != data:
            _write(path + ".bak", data)
        return "ok"
    backup = _load(path + ".bak")
    if backup is None:
        return "damaged"
    os.replace(path, "%s.damaged-%d" % (path, int(time.time())))
    _write(path, backup)
    return "restored"


def heal(path):
    with _locked(path):
        return _heal(path)


def update(path, change):
    """Apply change(dict) in place. A missing file starts empty; a damaged
    one with no backup raises rather than being replaced with a near-empty one."""
    with _locked(path):
        if _heal(path) == "damaged":
            raise ValueError("%s is damaged and has no usable backup" % path)
        data = _load(path) or {}
        change(data)
        _write(path, data)
        _write(path + ".bak", data)
        return data


if __name__ == "__main__":
    if len(sys.argv) != 3 or sys.argv[1] != "heal":
        sys.exit("Usage: er_json_store.py heal <file>")
    print(heal(sys.argv[2]))
