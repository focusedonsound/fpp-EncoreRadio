#!/bin/bash
# FPP Command: Encore Radio - Sync Spotify Service

set -euo pipefail

PLUGIN_DIR="$(dirname "$(dirname "$0")")"

# Also the settings page's way to ask root for a repair when it can't read
# its own settings (www/er_config_lock.php) - reusing this command means no
# new entry in descriptions.json, so no fppd restart on update.
for f in encoreradio.json trial_state.json; do
    python3 "${PLUGIN_DIR}/scripts/er_json_store.py" heal "/home/fpp/media/plugindata/fpp-EncoreRadio/${f}" >/dev/null 2>&1 || true
done

exec bash "${PLUGIN_DIR}/scripts/er_sync_spotify_service.sh"
