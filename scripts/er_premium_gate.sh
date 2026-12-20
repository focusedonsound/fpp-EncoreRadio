#!/usr/bin/env bash
# Encore Radio - premium feature gate (Pandora, Spotify, multi-source rotation).
#
# M5's license server (see fpp-EncoreRadio-license-server repo). Every
# call to it is still wrapped to fail soft (log + continue) rather than
# hard-block premium features on a network hiccup or the server being
# briefly down - that's intentional, not a leftover from when this was a
# placeholder.
#
# Trial: 10 cumulative hours of PREMIUM playback (not calendar time - see
# build plan for why usage-based beats calendar-based). No license key ->
# gate on trialSecondsUsed. License key present -> best-effort online
# validation with a grace period if the server can't be reached (common
# practice - a network hiccup or the server being down shouldn't brick a
# paying user's show).
#
# Usage:
#   bash er_premium_gate.sh check   -> exit 0 if allowed, 1 if blocked (prints reason to stdout)
#   bash er_premium_gate.sh remaining-seconds -> prints trial seconds remaining (0 if licensed or exhausted)

set -uo pipefail

LICENSE_SERVER_BASE="https://encoreradio-license.nscilingo.workers.dev/api"
CFG_FILE="/home/fpp/media/plugindata/fpp-EncoreRadio/encoreradio.json"
# Trial-hour tracking is entirely local and entirely separate from the
# license server - see er_track_usage.sh for why nothing here is ever
# reported anywhere. The only network call in this whole script is
# validate_license_key(), and only for operators who've entered a paid key.
TRIAL_FILE="/home/fpp/media/plugindata/fpp-EncoreRadio/trial_state.json"
LOG_FILE="${MEDIADIR:-/home/fpp/media}/logs/plugin-fpp-EncoreRadio.log"
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
TRIAL_LIMIT_SECONDS=$((10 * 3600))

# shellcheck source=lib_curl_secure.sh
source "${HERE}/lib_curl_secure.sh"
# shellcheck source=lib_status.sh
source "${HERE}/lib_status.sh"

ts() { date '+%Y-%m-%d %H:%M:%S'; }
log() { echo "[$(ts)] [premium-gate] $*" >> "$LOG_FILE"; }

LICENSE_KEY="$(python3 -c "
import json
try:    print(json.load(open('$CFG_FILE')).get('license', {}).get('key', ''))
except: print('')
" 2>/dev/null)"
TRIAL_USED="$(python3 -c "
import json
try:    print(int(json.load(open('$TRIAL_FILE')).get('trialSecondsUsed', 0)))
except: print(0)
" 2>/dev/null)"
[[ -z "$TRIAL_USED" ]] && TRIAL_USED=0

validate_license_key() {
    local hwid
    hwid="$(bash "${HERE}/er_hwid.sh" 2>/dev/null)"

    # mktemp, not a fixed name: this runs as root, and a fixed world-
    # writable /tmp path could be pre-planted as a symlink by any local
    # user to have curl -o write/truncate an arbitrary file.
    local resp_file
    resp_file="$(mktemp /tmp/encoreradio_validate.XXXXXX)" || return 1
    # trap ensures this is removed even on an early return (grace-period
    # allow below), not just the success path.
    trap 'rm -f "$resp_file"' RETURN

    # No "|| echo 000" fallback: curl's -w already prints "000" on its own
    # for a connection failure - the fallback double-fired on top of it,
    # confirmed on real hardware (see er_announce_scheduler.sh for the
    # same fix and fuller explanation).
    local http_code
    local validate_cfg="header = \"Content-Type: application/json\"
data = \"$(er_curl_cfg_escape "{\"key\":\"${LICENSE_KEY}\",\"hwid\":\"${hwid}\"}")\""
    http_code="$(er_curl_secure "$validate_cfg" -s -m 8 -o "$resp_file" -w '%{http_code}' \
        -X POST "${LICENSE_SERVER_BASE}/validate" 2>/dev/null)"

    if [[ "$http_code" == "200" ]]; then
        local valid
        valid="$(python3 -c "import json; print(json.load(open('$resp_file')).get('valid', False))" 2>/dev/null)"
        if [[ "$valid" == "True" ]]; then
            log "License validated OK"
            er_write_status license_status.json state=valid "keyTail=${LICENSE_KEY: -4}"
            return 0
        else
            local reason
            reason="$(python3 -c "import json; print(json.load(open('$resp_file')).get('reason', ''))" 2>/dev/null)"
            log "License server rejected key (not valid${reason:+: $reason})"
            er_write_status license_status.json state=rejected "reason=${reason//[^a-z_]/}" "keyTail=${LICENSE_KEY: -4}"
            return 2
        fi
    elif [[ "$http_code" == "000" ]]; then
        log "WARNING: license server unreachable (network issue) - grace-period allow"
        er_write_status license_status.json state=unreachable "keyTail=${LICENSE_KEY: -4}"
        return 0
    else
        log "License server returned HTTP $http_code - grace-period allow"
        er_write_status license_status.json state=unreachable "keyTail=${LICENSE_KEY: -4}"
        return 0
    fi
}

cmd_check() {
    if [[ -n "$LICENSE_KEY" ]]; then
        if validate_license_key; then
            echo "licensed"
            exit 0
        else
            echo "License key present but rejected by the license server - check your key on the Encore Radio page."
            exit 1
        fi
    fi

    if [[ "$TRIAL_USED" -lt "$TRIAL_LIMIT_SECONDS" ]]; then
        echo "trial"
        exit 0
    fi

    echo "Trial hours used up. Enter a license key on the Encore Radio page to keep using Pandora, SiriusXM, or Spotify."
    exit 1
}

cmd_remaining_seconds() {
    if [[ -n "$LICENSE_KEY" ]]; then
        echo 0
        return
    fi
    local remaining=$((TRIAL_LIMIT_SECONDS - TRIAL_USED))
    [[ "$remaining" -lt 0 ]] && remaining=0
    echo "$remaining"
}

case "${1:-}" in
    check) cmd_check ;;
    remaining-seconds) cmd_remaining_seconds ;;
    *)
        echo "Usage: $0 {check|remaining-seconds}" >&2
        exit 2
        ;;
esac
