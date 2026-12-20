#!/bin/bash
# FPP Command: Encore Radio - Start
#
# Picks the source to play - normally just config's flat "source" field,
# but Rotation (premium) can pick something different for right now on a
# schedule, and Fallback (free) walks a chain of sources if the first
# choice fails to start - then starts it via er_start_source.sh, starts
# the announcement scheduler, and (if Rotation and/or Fallback are
# enabled) the playback_scheduler.sh watchdog that keeps re-checking
# afterward. If the source is customstream and 2+ Internet Radio stations
# are configured, also starts the free customstream_watchdog.sh failover
# watchdog.
#
# Optional $1 = an Internet Radio station name (passed by the "Encore
# Radio - Play Station" command). When given, that station becomes the
# active customstream and plays regardless of the configured source or
# what Rotation would pick for right now.

set -uo pipefail

REQUESTED_STATION="${1:-}"

CFG_FILE="/home/fpp/media/plugindata/fpp-EncoreRadio/encoreradio.json"
LOG_FILE="${MEDIADIR:-/home/fpp/media}/logs/plugin-fpp-EncoreRadio.log"
STATE_DIR="/home/fpp/media/plugins/fpp-EncoreRadio/state"
PLUGIN_DIR="$(dirname "$(dirname "$0")")"
HERE="${PLUGIN_DIR}/scripts"
mkdir -p "$STATE_DIR" 2>/dev/null || true

# shellcheck source=../scripts/lib_playback_schedule.sh
source "${HERE}/lib_playback_schedule.sh"

ts() { date '+%Y-%m-%d %H:%M:%S'; }
log() { echo "[$(ts)] [fpp-cmd-start] $*" >> "$LOG_FILE"; }

HEALED="$(python3 "${HERE}/er_json_store.py" heal "$CFG_FILE" 2>/dev/null || true)"
[[ "$HEALED" == "restored" ]] && log "WARNING: settings file was damaged - restored the last good copy"

if [[ ! -f "$CFG_FILE" ]]; then
    log "ERROR: config not found: $CFG_FILE"
    exit 1
fi

CONFIGURED_SOURCE="$(python3 -c "
import json
try:    print(json.load(open('$CFG_FILE')).get('source', ''))
except: print('')
" 2>/dev/null || echo "")"

ROT_ON="$(er_feature_enabled rotation)"
FB_ON="$(er_feature_enabled fallback)"

# Rotation is premium; Fallback is free and never gated - see
# docs/how-it-works.md. Only Rotation's own check depends on the
# premium gate; Fallback runs regardless.
ROT_ACTIVE=0
if [[ -n "$REQUESTED_STATION" ]]; then
    STATION_JSON="$(er_find_customstream_station "$REQUESTED_STATION")"
    if [[ -z "$STATION_JSON" ]]; then
        log "ERROR: no Internet Radio station named '$REQUESTED_STATION' (check Saved Stations on the Encore Radio page)"
        exit 1
    fi
    er_set_customstream_active "$STATION_JSON"
    CONFIGURED_SOURCE="customstream"
    log "Station requested: '$REQUESTED_STATION' - skipping Rotation's pick"
elif [[ "$ROT_ON" == "True" ]]; then
    GATE_MSG="$(bash "${HERE}/er_premium_gate.sh" check)" && GATE_RC=0 || GATE_RC=$?
    if [[ "$GATE_RC" -eq 0 ]]; then
        ROT_ACTIVE=1
    else
        log "Rotation configured but not usable right now: $GATE_MSG - using configured source only"
    fi
fi

INITIAL_SOURCE="$CONFIGURED_SOURCE"
if [[ "$ROT_ACTIVE" -eq 1 ]]; then
    ROTATION_PICK="$(er_rotation_target)"
    if [[ -n "$ROTATION_PICK" ]]; then
        INITIAL_SOURCE="$ROTATION_PICK"
        log "Rotation: schedule picks '$ROTATION_PICK' for right now"
    else
        log "Rotation: no schedule entry matches right now - using configured source"
    fi
fi

if [[ -z "$INITIAL_SOURCE" ]]; then
    log "ERROR: no source configured (encoreradio.json 'source' is empty, and no Rotation entry matches right now)"
    exit 1
fi

log "START source=$INITIAL_SOURCE"

if bash "${HERE}/er_start_source.sh" "$INITIAL_SOURCE"; then
    STARTED_SOURCE="$INITIAL_SOURCE"
elif [[ "$FB_ON" == "True" ]]; then
    log "$INITIAL_SOURCE failed to start - trying Fallback chain"
    STARTED_SOURCE=""
    TRY="$INITIAL_SOURCE"
    while :; do
        TRY="$(er_next_fallback_target "$TRY")"
        [[ -z "$TRY" ]] && break
        log "Fallback: trying $TRY"
        if bash "${HERE}/er_start_source.sh" "$TRY"; then
            STARTED_SOURCE="$TRY"
            break
        fi
    done
    if [[ -z "$STARTED_SOURCE" ]]; then
        log "ERROR: every source in the Fallback chain failed to start"
        exit 1
    fi
else
    log "ERROR: $INITIAL_SOURCE failed to start (Fallback not enabled)"
    exit 1
fi

log "Playing: $STARTED_SOURCE"

ANNOUNCE_PID_FILE="${STATE_DIR}/announce_scheduler.pid"
if [[ "$(er_feature_enabled announce)" != "True" ]]; then
    log "Announcements not configured, skipping scheduler"
elif [[ -f "$ANNOUNCE_PID_FILE" ]] && kill -0 "$(cat "$ANNOUNCE_PID_FILE" 2>/dev/null)" 2>/dev/null; then
    log "Announcement scheduler already running, leaving it be"
else
    nohup bash "${HERE}/er_announce_scheduler.sh" >> "$LOG_FILE" 2>&1 &
    echo $! > "$ANNOUNCE_PID_FILE"
    log "Announcement scheduler started pid=$(cat "$ANNOUNCE_PID_FILE")"
fi

PLAYBACK_SCHED_PID_FILE="${STATE_DIR}/playback_scheduler.pid"
if [[ "$ROT_ACTIVE" -eq 1 || "$FB_ON" == "True" ]]; then
    if [[ -f "$PLAYBACK_SCHED_PID_FILE" ]] && kill -0 "$(cat "$PLAYBACK_SCHED_PID_FILE" 2>/dev/null)" 2>/dev/null; then
        log "Playback scheduler already running, leaving it be"
    else
        nohup bash "${HERE}/er_playback_scheduler.sh" >> "$LOG_FILE" 2>&1 &
        echo $! > "$PLAYBACK_SCHED_PID_FILE"
        log "Playback scheduler started pid=$(cat "$PLAYBACK_SCHED_PID_FILE")"
    fi
fi

# Internet Radio failover (free) - independent of Rotation/Fallback and
# not gated by er_premium_gate.sh. Only starts if there are 2+ stations
# configured (active + at least one Saved Station); with just one URL
# there's nothing to fail over to.
CUSTOMSTREAM_WATCHDOG_PID_FILE="${STATE_DIR}/customstream_watchdog.pid"
if [[ "$STARTED_SOURCE" == "customstream" ]]; then
    CUR_STREAM_URL="$(python3 -c "
import json
try:    print(json.load(open('$CFG_FILE')).get('customstream', {}).get('streamUrl', ''))
except: print('')
" 2>/dev/null)"
    if [[ -n "$(er_next_customstream_target "$CUR_STREAM_URL")" ]]; then
        if [[ -f "$CUSTOMSTREAM_WATCHDOG_PID_FILE" ]] && kill -0 "$(cat "$CUSTOMSTREAM_WATCHDOG_PID_FILE" 2>/dev/null)" 2>/dev/null; then
            log "Internet Radio failover watchdog already running, leaving it be"
        else
            nohup bash "${HERE}/er_customstream_watchdog.sh" >> "$LOG_FILE" 2>&1 &
            echo $! > "$CUSTOMSTREAM_WATCHDOG_PID_FILE"
            log "Internet Radio failover watchdog started pid=$(cat "$CUSTOMSTREAM_WATCHDOG_PID_FILE")"
        fi
    fi
fi

# SiriusXM anti-idle keepalive (free) - periodically re-tunes SiriusXM so its
# server-side ~4h "Are you still there?" idle gate never trips during
# unattended overnight playback. On by default; see er_sxm_keepalive.sh.
# er_ensure_sxm_keepalive (lib_playback_schedule.sh) honours the config toggle
# and is a no-op if the watchdog is already running.
if [[ "$STARTED_SOURCE" == "siriusxm" ]]; then
    er_ensure_sxm_keepalive
    if [[ -f "${STATE_DIR}/sxm_keepalive.pid" ]]; then
        log "SiriusXM keepalive watchdog running pid=$(cat "${STATE_DIR}/sxm_keepalive.pid")"
    fi
fi
