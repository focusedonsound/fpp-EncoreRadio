# Encore Radio - small "last known status" files for the plugin page.
#
# The page runs as fpp and can't ask root-side scripts how things went, so
# those scripts leave a note in state/: whether the license server accepted
# the key, whether SiriusXM accepted the login, and when. World-readable,
# so never put a secret in one (a key's last 4 characters at most).
#
# Usage: er_write_status <file name> key=value ...   ("true"/"false" -> bool)

ER_STATUS_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/state"

er_write_status() {
    local name="$1"; shift
    mkdir -p "$ER_STATUS_DIR" 2>/dev/null || true
    python3 - "${ER_STATUS_DIR}/${name}" "$@" <<'PY' 2>/dev/null || true
import json, os, sys, time
path = sys.argv[1]
data = {"at": int(time.time())}
for kv in sys.argv[2:]:
    k, _, v = kv.partition("=")
    data[k] = {"true": True, "false": False}.get(v, v)
tmp = path + ".tmp"
with open(tmp, "w") as f:
    json.dump(data, f)
if os.geteuid() == 0:
    st = os.stat(os.path.dirname(path))
    os.chown(tmp, st.st_uid, st.st_gid)
os.chmod(tmp, 0o644)
os.replace(tmp, path)
PY
}
