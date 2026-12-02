#!/usr/bin/env bash
# Encore Radio - Pandora backend (premium tier), via Pianobar.
#
# Pianobar is a long-standing open-source headless Pandora client - the
# same shape as librespot for Spotify: log in once (credentials live in
# config/encoreradio.json, same as any other credential field), then it
# runs unattended.
#
# NOTE (open item, flagged in the build plan): this captures Pianobar's
# audio via a dedicated PulseAudio null-sink + monitor source rather than
# guessing at libao's raw-fifo output format. On FPP 9.x this is exactly
# what PulseAudio is for. On FPP 10.x (PipeWire), whether `pactl`/`ffmpeg -f
# pulse` against the pipewire-pulse compatibility socket works the same way
# needs to be confirmed on real hardware during M1 verification - if not,
# this backend needs an alternate capture path on 10.x.

set -euo pipefail

CFG_FILE="/home/fpp/media/plugindata/fpp-EncoreRadio/encoreradio.json"
STATE_DIR="/home/fpp/media/plugins/fpp-EncoreRadio/state"
LOG_FILE="${MEDIADIR:-/home/fpp/media}/logs/plugin-fpp-EncoreRadio.log"
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
SINK_NAME="encoreradio_pandora"
PIANOBAR_CTL="${STATE_DIR}/pianobar.fifo"
PIANOBAR_PID="${STATE_DIR}/pianobar.pid"
# Under plugindata/, not state/ - this is a plaintext Pandora password
# (pianobar's config format has no secret-redaction of its own), and
# §14.11 puts credential-bearing files under plugindata/<repoName>/,
# same as encoreradio.json itself, not state/.
PIANOBAR_HOME="/home/fpp/media/plugindata/fpp-EncoreRadio/pianobar_home"

mkdir -p "$STATE_DIR" "$PIANOBAR_HOME/.config/pianobar" 2>/dev/null || true

ts() { date '+%Y-%m-%d %H:%M:%S'; }
log() { echo "[$(ts)] [pandora] $*" >> "$LOG_FILE"; }

cfg() {
    python3 -c "
import json
try:    print(json.load(open('$CFG_FILE')).get('pandora', {}).get('$1', ''))
except: print('')
" 2>/dev/null || echo ""
}

# The "&& GATE_RC=0 || GATE_RC=$?" form (not a plain assignment) matters
# under `set -e`: a plain `VAR="$(cmd)"` assignment aborts the script
# immediately on cmd's nonzero exit, before GATE_RC is ever captured or
# the error below is logged - confirmed on real hardware, where a blocked
# gate exited correctly but silently, with no "ERROR:" line ever written.
GATE_MSG="$(bash "${HERE}/er_premium_gate.sh" check)" && GATE_RC=0 || GATE_RC=$?
if [[ "$GATE_RC" -ne 0 ]]; then
    log "ERROR: $GATE_MSG"
    exit 1
fi
log "Premium gate: $GATE_MSG"

# Strips CR/LF so a value can never inject a second pianobar config
# directive (e.g. a newline followed by "event_command = ...", which
# pianobar would run as root) - pianobar's config format has no quoting
# and reads one directive per line, so a bare newline in any field is
# the entire attack surface here.
strip_crlf() { printf '%s' "${1//$'\r'/}" | tr -d '\n'; }

USERNAME="$(strip_crlf "$(cfg username)")"
PASSWORD="$(strip_crlf "$(cfg password)")"
STATION_ID="$(cfg stationId)"
# Station ID is meant to be purely numeric (a Pandora station ID) - strip
# anything else defensively even though it only ever comes from our own
# search UI, not free-text entry.
STATION_ID="${STATION_ID//[^0-9]/}"

if [[ -z "$USERNAME" || -z "$PASSWORD" ]]; then
    log "ERROR: Pandora username/password not configured"
    exit 1
fi

# Isolated pianobar config (own HOME) so this plugin never touches a
# system-wide pianobar config another user/process might have.
#
# autostart_station is pianobar's own real config option for this (matched
# by exact station ID via PianoFindStationById - see src/main.c/settings.c
# in PromyLOPh/pianobar) - not something invented here. The previous
# approach tried to answer pianobar's interactive "Select station:" prompt
# over its control fifo with "s<id>", which is invalid input on two counts:
# that prompt only accepts a plain numeric LIST POSITION, or otherwise
# treats the text as a station-NAME substring filter (confirmed by reading
# BarUiSelectStation() in src/ui.c) - a raw numeric station ID matches
# neither, so pianobar just sat at that prompt forever, never actually
# starting playback despite the process staying alive.
cat > "${PIANOBAR_HOME}/.config/pianobar/config" <<EOF
user = ${USERNAME}
password = ${PASSWORD}
audio_quality = medium
EOF
if [[ -n "$STATION_ID" ]]; then
    echo "autostart_station = ${STATION_ID}" >> "${PIANOBAR_HOME}/.config/pianobar/config"
fi
chmod 600 "${PIANOBAR_HOME}/.config/pianobar/config"

# Force libao (pianobar's audio library) to use its PulseAudio driver, scoped
# to this isolated HOME. EncoreRadio captures pianobar through a PulseAudio
# null sink + monitor (ensure_null_sink below, then the relay), so pianobar
# MUST output to pulse, never ALSA. FPP 10.x (PipeWire) ships
# /etc/libao.conf with `default_driver=alsa`, which sends pianobar straight to
# a nonexistent ALSA device - "/!\ Cannot open audio device" - and it exits
# within seconds producing no sound, leaving the null sink idle. libao reads
# $HOME/.libao (pianobar runs with HOME="$PIANOBAR_HOME" below), so writing it
# here overrides the system default for pianobar ONLY and never touches FPP's
# own libao config. PULSE_SINK at launch then routes the stream to our sink.
# Confirmed on real hardware (Clark, FPP v2026-11): without this, pianobar
# logs in and fetches tracks fine but no audio ever reaches the sink.
printf 'default_driver=pulse\n' > "${PIANOBAR_HOME}/.libao"
chmod 644 "${PIANOBAR_HOME}/.libao"

# This script runs as root (FPP Command dispatch), so the file above and
# the directories mkdir -p just created are root-owned by default - same
# reasoning as the descriptions.json hash file in fpp_install.sh: left
# root-owned, a remote backup/rsync running as fpp can't read it, and the
# rest of plugindata/fpp-EncoreRadio/ is fpp:fpp throughout.
chown -R fpp:fpp "$PIANOBAR_HOME" 2>/dev/null || true

ensure_null_sink() {
    if ! pactl list short sinks 2>/dev/null | grep -q "$SINK_NAME"; then
        log "Creating PulseAudio null sink: $SINK_NAME"
        pactl load-module module-null-sink sink_name="$SINK_NAME" \
            sink_properties=device.description="EncoreRadio-Pandora" >/dev/null 2>&1 || {
            log "ERROR: failed to create null sink $SINK_NAME"
            exit 1
        }
    fi
}

start_pianobar() {
    [[ -p "$PIANOBAR_CTL" ]] || mkfifo "$PIANOBAR_CTL"

    log "Starting pianobar (station=${STATION_ID:-no station configured, using Pandora default})"
    HOME="$PIANOBAR_HOME" PULSE_SINK="$SINK_NAME" \
        nohup pianobar < "$PIANOBAR_CTL" >> "$LOG_FILE" 2>&1 &
    echo $! > "$PIANOBAR_PID"

    # Keep the control fifo open for writes so pianobar doesn't see EOF
    # and exit; also lets er_stop.sh send a clean 'q' quit command later.
    # Station selection itself is handled entirely by autostart_station in
    # the config written above - nothing to send here.
    exec 3>"$PIANOBAR_CTL"
}

ensure_null_sink
start_pianobar
bash "${HERE}/er_track_usage.sh" start

log "Starting relay from sink monitor: ${SINK_NAME}.monitor"
"${HERE}/er_relay.sh" start pulse-source "${SINK_NAME}.monitor"
