<?php
$configFile = "/home/fpp/media/plugindata/fpp-EncoreRadio/encoreradio.json";

require_once __DIR__ . "/er_config_lock.php";

function erLoadConfig($path, &$state) {
  $cfg = [
    "source" => "",
    "relay" => ["port" => 8123],
    "volume" => 70,
    "customstream" => ["name" => "", "streamUrl" => "", "saved" => []],
    "netshare" => ["sharePath" => "", "username" => "", "password" => "", "folder" => ""],
    "rotation" => ["enabled" => false, "entries" => []],
    "fallback" => ["enabled" => false, "chain" => []],
    "tunein" => ["stationId" => "", "stationName" => "", "streamUrl" => ""],
    "pandora" => ["username" => "", "password" => "", "stationId" => "", "stationName" => ""],
    "siriusxm" => ["username" => "", "password" => "", "channel" => "", "channelName" => "", "proxyPort" => 8124, "bitrate" => "128k", "keepalive" => ["enabled" => true, "intervalMinutes" => 180]],
    "spotify" => ["clientId" => "", "clientSecret" => "", "accessToken" => "", "refreshToken" => "", "tokenExpiresAt" => 0, "playlistUri" => "", "playlistName" => "", "deviceName" => ""],
    "announce" => ["enabled" => false, "slot" => "", "mode" => "cadence", "cadenceMinutes" => 15, "times" => []],
    "license" => ["key" => ""],
    "ui" => ["onboardingSeen" => false, "onboardingTourEnabled" => true],
  ];
  $stored = [];
  $state = erConfigRead($path, $stored);
  return array_replace_recursive($cfg, $stored);
}

// Trial-hour tracking lives in its own file, separate from settings - see
// scripts/er_premium_gate.sh / er_track_usage.sh.
function erLoadTrialSecondsUsed($path) {
  if (file_exists($path)) {
    $j = json_decode(@file_get_contents($path), true);
    if (is_array($j)) return (int)($j["trialSecondsUsed"] ?? 0);
  }
  return 0;
}

// Talks to Announcement Assistant through its own api.php endpoint
// (GET /api/plugin/fpp-AnnouncementAssistant/slots) rather than reading
// announcementassistant.json directly - Plugin Guidelines §5 (talk to
// another plugin through its own interface, not its files). Returns
// ["installed" => bool, "slots" => array] rather than just the slot
// list - a reachable endpoint that happens to return zero slots (AA
// installed, but no buttons configured yet) must not be mistaken for
// "AA isn't installed".
function erLoadAAStatus() {
  $ch = curl_init("http://127.0.0.1/api/plugin/fpp-AnnouncementAssistant/slots");
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 5,
  ]);
  $resp = curl_exec($ch);
  $ok = curl_errno($ch) === 0 && curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200;
  curl_close($ch);
  if (!$ok) return ["installed" => false, "slots" => []];

  $j = json_decode((string)$resp, true);
  return ["installed" => true, "slots" => is_array($j) ? $j : []];
}

$configState = "";
$cfg = erLoadConfig($configFile, $configState);
$configError = ($configState === "ok" || $configState === "missing") ? "" : erConfigErrorMessage($configState);
if ($configError !== "") $cfg["ui"]["onboardingSeen"] = true; // no walkthrough over an error
$aaStatus = erLoadAAStatus();
$aaSlots = $aaStatus["slots"];
$aaInstalled = $aaStatus["installed"];
$spotifyConnected = trim((string)$cfg["spotify"]["refreshToken"]) !== "";
$raspotifyInstalled = file_exists("/usr/bin/librespot");
// SiriusXM (premium, Alpha) runs the aiosxm proxy from its own venv - absent
// when the box's architecture/Python is unsupported, or the install's pip
// step failed. Mirrors $raspotifyInstalled for the Spotify card.
$aiosxmInstalled = file_exists("/home/fpp/media/plugindata/fpp-EncoreRadio/aiosxm-venv/bin/aiosxm-proxy");

// Cached SiriusXM channel lineup (written by the "Encore Radio - Load SiriusXM
// Channels" command via the "Connect & load channels" button). Pre-populates
// the channel picker on page load so the user doesn't have to re-fetch every
// visit. Absent/empty until they've loaded it at least once.
$sxmChannels = [];
$sxmChannelsFetchedAt = 0;
$sxmChannelsFile = "/home/fpp/media/plugins/fpp-EncoreRadio/state/sxm_channels.json";
if (file_exists($sxmChannelsFile)) {
  $sxmCache = json_decode(@file_get_contents($sxmChannelsFile), true);
  if (is_array($sxmCache) && ($sxmCache["status"] ?? "") === "ok" && is_array($sxmCache["channels"] ?? null)) {
    $sxmChannels = $sxmCache["channels"];
    $sxmChannelsFetchedAt = (int)($sxmCache["fetchedAt"] ?? 0);
  }
}

$hasLicenseKey = trim((string)$cfg["license"]["key"]) !== "";

// Last results the root-side scripts left in state/ (scripts/lib_status.sh).
// Each is only shown if it's about the key/login on the page right now.
function erReadStatus($name) {
  $j = json_decode((string)@file_get_contents(__DIR__ . "/../state/" . $name), true);
  return is_array($j) ? $j : null;
}
$licenseStatus = erReadStatus("license_status.json");
if ($licenseStatus && ($licenseStatus["keyTail"] ?? "") !== substr(trim((string)$cfg["license"]["key"]), -4)) $licenseStatus = null;
$sxmLogin = erReadStatus("sxm_login.json");
$sxmUserHash = substr(hash("sha256", strtolower(trim((string)$cfg["siriusxm"]["username"]))), 0, 12);
if ($sxmLogin && ($sxmLogin["userHash"] ?? "") !== $sxmUserHash) $sxmLogin = null;
$trialSecondsUsed = erLoadTrialSecondsUsed("/home/fpp/media/plugindata/fpp-EncoreRadio/trial_state.json");
$trialSecondsRemaining = max(0, (10 * 3600) - $trialSecondsUsed);
$trialHoursRemaining = round($trialSecondsRemaining / 3600, 1);
// Pandora/Spotify/Rotation (premium) are unlocked by the free trial
// (while it has hours left) or an existing license key - never by
// anything requiring a network call or an email address. Source
// Fallback is free (auto-recovery, not a premium capability) and free
// sources (customstream/netshare/TuneIn) are never gated at all.
// Enforced again server-side in save.php, not just here.
$premiumUnlocked = $trialSecondsRemaining > 0 || $hasLicenseKey;
?>

<style>
/* Bootstrap 5's own semantic colour variables, with the plugin's
   original hand-picked hex as the var() fallback - FPP 9.x/Bootstrap 4
   never defines --bs-primary etc, so this renders pixel-identical to
   before there. FPP 10.x/Bootstrap 5 does define them (confirmed on
   real hardware against fpp-bootstrap-5-3.css), so these pick up
   whatever FPP's own theme actually uses instead of a separate custom
   palette - including under [data-bs-theme="dark"], same as the
   walkthrough popup fix above. Hover/focus darken via a CSS filter
   rather than a second hardcoded hex per state - that adapts to
   whichever base colour actually resolved, on either FPP version,
   without this block needing to hardcode yet another shade per button
   variant. (FPP 9.x's Bootstrap 4 dark theme renders btn-outline-light
   as white-on-white - same reasoning as Announcement Assistant/HDMI
   CEC+ for staying off that class entirely, var() fallback aside.) */
.er-btn {
  display: inline-flex;
  align-items: center;
  gap: .3rem;
  padding: .35rem .8rem;
  font-size: .875rem;
  font-weight: 500;
  line-height: 1.5;
  text-align: center;
  white-space: nowrap;
  cursor: pointer;
  border: 1px solid var(--bs-primary, #1a6eb5);
  border-radius: .3rem;
  text-decoration: none !important;
  background-color: var(--bs-primary, #1a6eb5);
  color: #fff !important;
  transition: filter .15s ease-in-out;
  vertical-align: middle;
}
.er-btn:hover, .er-btn:focus {
  filter: brightness(85%);
  color: #fff !important;
  text-decoration: none !important;
}
.er-btn-secondary {
  background-color: var(--bs-secondary, #6c757d);
  border-color: var(--bs-secondary, #6c757d);
}
.er-btn-success {
  background-color: var(--bs-success, #198754);
  border-color: var(--bs-success, #198754);
}
.er-btn-danger {
  background-color: var(--bs-danger, #b02a37);
  border-color: var(--bs-danger, #b02a37);
}
.er-btn:disabled, .er-btn.disabled {
  opacity: .55;
  cursor: not-allowed;
  pointer-events: none;
}
.er-pill {
  display: inline-flex; align-items: center; gap: .3rem;
  padding: .25rem .65rem; border-radius: 999px; font-size: .8rem; font-weight: 600;
  color: #fff; white-space: nowrap;
}
@media (max-width: 640px) {
  .er-page-header { flex-wrap: wrap !important; row-gap: .5rem; }
  .er-page-header > *:first-child { flex: 1 1 100%; }
  .er-link-row { flex-wrap: wrap; width: 100%; }
  /* The fixed 160px label-column width (Slot/Priority N/License Key)
     is fine on desktop but eats close to half a phone-width screen,
     squeezing the actual control into what's left. Let it size to its
     own (short) text instead, freeing that space back up for the
     control next to it - same rows, same table, just not pinned to a
     desktop-sized column below this breakpoint. */
  .er-label-cell { width: auto !important; white-space: nowrap; }
}

#er-tour-highlight {
  position: fixed; z-index: 10050; pointer-events: none;
  border: 2px solid var(--bs-primary, #1a6eb5); border-radius: 6px;
  box-shadow: 0 0 0 4000px rgba(0,0,0,0.45);
  transition: top 0.2s, left 0.2s, width 0.2s, height 0.2s;
}
/* var()'s fallback (the second argument) covers FPP 9.x/Bootstrap 4,
   which never defines --bs-body-bg/--bs-body-color - renders identically
   to the old hardcoded #fff/#212529 there. On FPP 10.x/Bootstrap 5 with
   [data-bs-theme="dark"] set (see fpp-dark.css), these resolve to the
   real dark surface/text colors instead of a stark white popup glued
   onto an otherwise-dark page. */
#er-tour-popup {
  position: fixed; z-index: 10051; max-width: 340px; width: calc(100% - 24px);
  background-color: var(--bs-body-bg, #fff); color: var(--bs-body-color, #212529);
  border: 1px solid var(--bs-primary, #1a6eb5); border-radius: .4rem;
  box-shadow: 0 .5rem 1rem rgba(0,0,0,.35);
}
#er-tour-arrow {
  position: fixed; z-index: 10051; width: 0; height: 0;
  border-left: 9px solid transparent; border-right: 9px solid transparent;
}
.er-tour-arrow-below { border-top: 9px solid var(--bs-body-bg, #fff); }
.er-tour-arrow-above { border-bottom: 9px solid var(--bs-body-bg, #fff); }
</style>

<div class="d-flex justify-content-between align-items-center mb-2 er-page-header">
  <h2 class="mb-0"><i class="fas fa-fw fa-broadcast-tower"></i> Encore Radio
    <span id="er-live-status" class="er-pill align-middle" style="font-size:.8rem; display:none;"></span></h2>
  <div class="d-flex align-items-center gap-2 er-link-row">
    <a href="https://github.com/focusedonsound/fpp-EncoreRadio"
       target="_blank" rel="noopener noreferrer"
       class="er-btn">
      <i class="fas fa-fw fa-code-branch"></i> GitHub Repo
    </a>
    <a href="https://github.com/focusedonsound/fpp-EncoreRadio/issues"
       target="_blank" rel="noopener noreferrer"
       class="er-btn er-btn-secondary">
      <i class="fas fa-fw fa-bug"></i> Report an Issue
    </a>
  </div>
</div>

<!-- Two schedule banners, driven by the script below against FPP's own
     schedule. Default state (shown on first paint and left as-is on any API
     error, so an unreachable schedule API never silently suppresses the
     nudge): the "schedule it" reminder is visible, the stop-missing warning
     is hidden. The script then resolves to exactly one of three states:
       - no Start scheduled    -> show the reminder (schedule both)
       - Start but no Stop      -> show the stop-missing warning (overlap risk)
       - both Start and Stop    -> hide both
     No manual dismiss: purely schedule-driven, and a banner reappears if the
     relevant entry is ever removed. -->
<!-- NOTE: the flex layout lives on an INNER wrapper, not on the toggled outer
     div. Bootstrap's `d-flex` is `display:flex !important`, which overrides
     both an inline `display:none` and a JS `style.display='none'` - put on the
     outer div it makes the banner impossible to hide (it stays visible no
     matter what the script does). Keeping the outer div's display free of
     !important is what lets runCheck() actually show/hide these. -->
<div id="er-schedule-reminder" class="alert alert-warning mb-3" role="alert">
  <div class="d-flex align-items-center gap-2">
    <i class="fas fa-fw fa-calendar-check"></i>
    <div>
      <strong>Don't forget to schedule it!</strong> Encore Radio only plays
      when something runs its commands. For hands-off after-hours music, add
      two FPP Schedule entries: <strong>Encore Radio - Start</strong> at the
      time it should begin, and <strong>Encore Radio - Stop</strong> at the
      time it should end.
    </div>
  </div>
</div>
<div id="er-schedule-stop-warning" class="alert alert-danger mb-3" role="alert" style="display:none;">
  <div class="d-flex align-items-center gap-2">
    <i class="fas fa-fw fa-triangle-exclamation"></i>
    <div>
      <strong>No Stop is scheduled.</strong> You have an
      <strong>Encore Radio - Start</strong> entry but no
      <strong>Encore Radio - Stop</strong>. Encore Radio will keep playing until
      something stops it &mdash; if that runs into your light show, both audio
      streams play at the same time. Add an <strong>Encore Radio - Stop</strong>
      entry at the end of your after-hours window.
    </div>
  </div>
</div>
<script>
(function () {
  var reminder = document.getElementById('er-schedule-reminder');
  var stopWarn = document.getElementById('er-schedule-stop-warning');
  if (!reminder && !stopWarn) return;
  // Count an Encore Radio Start/Stop as "scheduled" whether it's a direct
  // Command schedule entry (.command on the schedule row) OR a command nested
  // inside a scheduled Playlist (people commonly schedule a playlist that runs
  // the commands). Only enabled entries count.
  var STARTERS = ['Encore Radio - Start', 'Encore Radio - Play Station'];
  var STOPPERS = ['Encore Radio - Stop'];

  // hs is rebuilt from scratch on every check (runCheck resets it) so the
  // banners always reflect the CURRENT schedule, not an accumulation of past
  // reads - the check re-runs on a timer and whenever the operator returns to
  // this tab, so editing the FPP schedule elsewhere updates the banner without
  // a manual page reload (a repeated point of confusion otherwise).
  var hs = { start: false, stop: false };
  var running = false; // guard so overlapping triggers don't run concurrently

  function scan(items) {
    // items: schedule rows or playlist entries, each with .command/.enabled
    if (!Array.isArray(items)) return;
    items.forEach(function (e) {
      if (!e || !e.enabled) return;
      if (STARTERS.indexOf(e.command) !== -1) hs.start = true;
      if (STOPPERS.indexOf(e.command) !== -1) hs.stop = true;
    });
  }

  function resolve() {
    if (!hs.start) {                 // nothing starts it yet
      if (reminder) reminder.style.display = '';
      if (stopWarn) stopWarn.style.display = 'none';
    } else if (!hs.stop) {           // starts but never stops - overlap hazard
      if (reminder) reminder.style.display = 'none';
      if (stopWarn) stopWarn.style.display = '';
    } else {                         // fully scheduled
      if (reminder) reminder.style.display = 'none';
      if (stopWarn) stopWarn.style.display = 'none';
    }
  }

  function runCheck() {
    if (running) return;             // a check is already in flight
    running = true;
    hs = { start: false, stop: false }; // fresh verdict each run
    var done = function () { running = false; };
    fetch('/api/schedule', { cache: 'no-store' })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (entries) {
        // On an unreadable schedule, leave the banners exactly as they are
        // (the on-load default, or whatever the last good check resolved to)
        // rather than flipping them on a transient API hiccup.
        if (!Array.isArray(entries)) { done(); return; }
        scan(entries); // direct Command schedule rows
        // Collect enabled scheduled Playlists - their contents may hold the
        // Start/Stop commands. De-duped; skipped entirely once we already have
        // both (no point fetching playlists we don't need).
        var names = {};
        entries.forEach(function (e) {
          if (e && e.enabled && e.type === 'playlist' && e.playlist) names[e.playlist] = true;
        });
        var list = Object.keys(names);
        if (!list.length || (hs.start && hs.stop)) { resolve(); done(); return; }

        return Promise.all(list.map(function (name) {
          return fetch('/api/playlist/' + encodeURIComponent(name), { cache: 'no-store' })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (pl) {
              if (!pl) return;
              scan(pl.leadIn);
              scan(pl.mainPlaylist);
              scan(pl.leadOut);
            })
            .catch(function () { /* a playlist we can't read - just skip it */ });
        })).then(function () { resolve(); done(); });
      })
      .catch(function () { done(); /* unreachable API: leave banners as-is */ });
  }

  runCheck();                        // on load
  setInterval(runCheck, 60000);      // re-check every 60s while the page is open
  // Re-check the moment the operator comes back to this tab - typically right
  // after editing the FPP schedule in another tab - so the banner updates at
  // once instead of on the next timer tick.
  document.addEventListener('visibilitychange', function () {
    if (document.visibilityState === 'visible') runCheck();
  });
  window.addEventListener('focus', runCheck);
})();
</script>

<p class="text-muted">
  Keep the show's radio station feel going after the lights go dark.
  A <strong>custom internet radio URL</strong>, a <strong>network
  share</strong> of your own music, and <strong>TuneIn</strong> are all
  free; <strong>Pandora</strong>, <strong>SiriusXM</strong>, and
  <strong>Spotify</strong> are premium features.
</p>

<p>
  <a href="#" id="er-onboarding-replay" class="small me-2"><i class="fas fa-fw fa-circle-play"></i> Replay walkthrough</a>
</p>

<p class="text-muted mb-3">
  Pandora and Spotify include a free 10-hour trial - choose a source
  below and get started, nothing to sign up for first.
</p>

<?php if ($configError !== ""): ?>
<div id="er-config-error" class="alert alert-danger">
  <i class="fas fa-fw fa-triangle-exclamation"></i>
  <strong>Settings not shown.</strong> <?php echo htmlspecialchars($configError); ?>
</div>
<?php endif; ?>

<form id="erForm" onsubmit="return false;">
<fieldset id="er-gate"<?php echo $configError !== "" ? " disabled" : ""; ?>>

  <div id="er-unsaved-banner" class="alert alert-warning py-2 px-3 mb-3" style="display:none;">
    <i class="fas fa-fw fa-triangle-exclamation"></i> You have un-saved changes.
  </div>

  <div class="fppTableWrapper fppTableWrapperAsTable mb-3" id="er-fieldset-source">
    <div class="fppTableContents">
      <table class="fppSelectableRowTable" style="width:100%;">
        <thead>
          <tr><th colspan="2" style="padding:8px;"><i class="fas fa-fw fa-satellite-dish"></i> Source</th></tr>
        </thead>
        <tbody>
          <tr>
            <td colspan="2" style="padding:8px;">
              <div class="d-flex gap-3 flex-wrap">
                <div class="form-check">
                  <input class="form-check-input" type="radio" name="source" id="er-source-customstream" value="customstream" <?php echo $cfg["source"] === "customstream" ? "checked" : ""; ?> />
                  <label class="form-check-label" for="er-source-customstream"><strong>Internet Radio (URL)</strong> <span class="text-muted small">- free</span></label>
                </div>
                <div class="form-check">
                  <input class="form-check-input" type="radio" name="source" id="er-source-netshare" value="netshare" <?php echo $cfg["source"] === "netshare" ? "checked" : ""; ?> />
                  <label class="form-check-label" for="er-source-netshare"><strong>Network Share</strong> <span class="text-muted small">- free</span></label>
                </div>
                <div class="form-check">
                  <input class="form-check-input" type="radio" name="source" id="er-source-tunein" value="tunein" <?php echo $cfg["source"] === "tunein" ? "checked" : ""; ?> />
                  <label class="form-check-label" for="er-source-tunein"><strong>TuneIn</strong> <span class="text-muted small">- free</span></label>
                </div>
                <div class="form-check">
                  <input class="form-check-input" type="radio" name="source" id="er-source-pandora" value="pandora" <?php echo $cfg["source"] === "pandora" ? "checked" : ""; ?> <?php echo $premiumUnlocked ? "" : "disabled"; ?> />
                  <label class="form-check-label" for="er-source-pandora"><strong>Pandora</strong> <span class="text-muted small">- premium<?php echo $premiumUnlocked ? "" : " (trial used up - enter a license key below to unlock)"; ?></span></label>
                </div>
                <div class="form-check">
                  <input class="form-check-input" type="radio" name="source" id="er-source-siriusxm" value="siriusxm" <?php echo $cfg["source"] === "siriusxm" ? "checked" : ""; ?> <?php echo $premiumUnlocked ? "" : "disabled"; ?> />
                  <label class="form-check-label" for="er-source-siriusxm"><strong>SiriusXM</strong> <span class="er-pill" style="background-color:var(--bs-secondary, #6c757d);">Alpha</span> <span class="text-muted small">- premium<?php echo $premiumUnlocked ? "" : " (trial used up - enter a license key below to unlock)"; ?></span></label>
                </div>
                <div class="form-check">
                  <input class="form-check-input" type="radio" name="source" id="er-source-spotify" value="spotify" <?php echo $cfg["source"] === "spotify" ? "checked" : ""; ?> <?php echo $premiumUnlocked ? "" : "disabled"; ?> />
                  <label class="form-check-label" for="er-source-spotify"><strong>Spotify</strong> <span class="text-muted small">- premium<?php echo $premiumUnlocked ? "" : " (trial used up - enter a license key below to unlock)"; ?></span></label>
                </div>
              </div>
            </td>
          </tr>

          <tr id="er-customstream-section" style="display:none;">
            <td colspan="2" style="padding:8px;">
              <table style="width:100%; max-width:520px;">
                <tr>
                  <td class="py-1">Station Name (label only)</td>
                  <td class="py-1"><input type="text" class="form-control form-control-sm" name="customstream_name" value="<?php echo htmlspecialchars($cfg["customstream"]["name"]); ?>" /></td>
                </tr>
                <tr>
                  <td class="py-1">Stream URL</td>
                  <td class="py-1"><input type="text" class="form-control form-control-sm" name="customstream_streamUrl" placeholder="http://example.com/stream.mp3" value="<?php echo htmlspecialchars($cfg["customstream"]["streamUrl"]); ?>" /></td>
                </tr>
              </table>
              <p class="small text-muted mt-2 mb-0">
                <i class="fas fa-fw fa-circle-info"></i>
                Any plain HTTP/HTTPS internet radio stream URL - handy for a
                station that isn't in TuneIn's directory. No login required.
              </p>
              <div class="mt-3">
                <div class="small text-muted mb-1">Saved Stations - keep as many as you like and switch between them anytime, free. Each name shows up in the <b>Encore Radio - Play Station</b> command, so FPP's Scheduler can play a different station at different times (e.g. one by day, another at night). When 2+ are saved, Encore Radio also automatically fails over down this list if the current stream drops.</div>
                <div id="er-customstream-saved-rows"></div>
                <div class="d-flex flex-wrap gap-2 align-items-center mt-2" style="max-width:45rem;">
                  <input type="text" class="form-control form-control-sm" id="er-station-new-name" placeholder="Station name (e.g. Night Chill)" style="flex:1 1 10rem;" />
                  <input type="text" class="form-control form-control-sm" id="er-station-new-url" placeholder="http://example.com/stream.mp3" style="flex:2 1 15rem;" />
                  <button type="button" class="er-btn er-btn-sm" id="er-station-add-btn" onclick="erAddOrUpdateStation()"><i class="fas fa-fw fa-plus"></i> Add Station</button>
                  <button type="button" class="er-btn er-btn-secondary er-btn-sm" id="er-station-cancel-btn" style="display:none;" onclick="erCancelStationEdit()">Cancel</button>
                </div>
                <button type="button" class="er-btn er-btn-secondary er-btn-sm mt-2" onclick="erSaveCurrentStation()"><i class="fas fa-fw fa-bookmark"></i> Save Current as a Station</button>
                <input type="hidden" name="customstream_saved_json" id="er-customstream-saved-json" />
              </div>
            </td>
          </tr>

          <tr id="er-netshare-section" style="display:none;">
            <td colspan="2" style="padding:8px;">
              <table style="width:100%; max-width:520px;">
                <tr>
                  <td class="py-1">Share Path</td>
                  <td class="py-1"><input type="text" class="form-control form-control-sm" name="netshare_sharePath" placeholder="//192.168.1.50/Music" value="<?php echo htmlspecialchars($cfg["netshare"]["sharePath"]); ?>" /></td>
                </tr>
                <tr>
                  <td class="py-1">Username</td>
                  <td class="py-1"><input type="text" class="form-control form-control-sm" name="netshare_username" placeholder="(leave blank for guest access)" value="<?php echo htmlspecialchars($cfg["netshare"]["username"]); ?>" /></td>
                </tr>
                <tr>
                  <td class="py-1">Password</td>
                  <td class="py-1">
                    <div class="d-flex gap-2 align-items-center">
                      <input type="password" class="form-control form-control-sm" name="netshare_password" id="er-netshare-password"
                             value="<?php echo $cfg["netshare"]["password"] !== "" ? "__unchanged__" : ""; ?>" />
                      <button type="button" class="er-btn er-btn-secondary" onclick="erToggleNetsharePassword()"><i class="fas fa-fw fa-eye"></i> Show</button>
                    </div>
                  </td>
                </tr>
                <tr>
                  <td class="py-1">Folder</td>
                  <td class="py-1"><input type="text" class="form-control form-control-sm" name="netshare_folder" placeholder="Christmas (leave blank for the share's root)" value="<?php echo htmlspecialchars($cfg["netshare"]["folder"]); ?>" /></td>
                </tr>
              </table>
              <p class="small text-muted mt-2 mb-0">
                <i class="fas fa-fw fa-circle-info"></i>
                Any existing SMB/CIFS share - a NAS, or a shared folder from
                a PC on the same network. Plays every audio file found in
                the chosen folder (and its subfolders), shuffled, on a
                loop - nothing needs to be copied onto this device.
              </p>
            </td>
          </tr>

          <tr id="er-tunein-section" style="display:none;">
            <td colspan="2" style="padding:8px;">
              <div class="d-flex gap-2 flex-wrap align-items-center">
                <input type="text" id="er-tunein-search" class="form-control form-control-sm" placeholder="Search TuneIn stations..." style="width:100%; max-width:320px;" />
                <button type="button" class="er-btn" onclick="erSearchTuneIn()"><i class="fas fa-fw fa-magnifying-glass"></i> Search</button>
                <span class="small text-muted">Selected station: <strong id="er-tunein-selected-name"><?php echo htmlspecialchars($cfg["tunein"]["stationName"]); ?></strong></span>
              </div>
              <div id="er-tunein-results" class="mt-2"></div>
              <input type="hidden" name="tunein_stationId" id="er-tunein-stationId" value="<?php echo htmlspecialchars($cfg["tunein"]["stationId"]); ?>" />
              <input type="hidden" name="tunein_stationName" id="er-tunein-stationName" value="<?php echo htmlspecialchars($cfg["tunein"]["stationName"]); ?>" />
              <input type="hidden" name="tunein_streamUrl" id="er-tunein-streamUrl" value="<?php echo htmlspecialchars($cfg["tunein"]["streamUrl"]); ?>" />
            </td>
          </tr>

          <tr id="er-pandora-section" style="display:none;">
            <td colspan="2" style="padding:8px;">
              <fieldset <?php echo $premiumUnlocked ? "" : "disabled"; ?> style="<?php echo $premiumUnlocked ? "" : "opacity:0.55;"; ?> border:0; padding:0; margin:0;">
              <?php if (!$premiumUnlocked): ?>
                <p class="small text-warning">
                  <i class="fas fa-fw fa-lock"></i>
                  Your 10-hour trial is used up - enter a license key below to keep using Pandora.
                </p>
              <?php endif; ?>
              <table style="width:100%; max-width:520px;">
                <tr>
                  <td class="py-1">Pandora Username</td>
                  <td class="py-1"><input type="text" class="form-control form-control-sm" name="pandora_username" value="<?php echo htmlspecialchars($cfg["pandora"]["username"]); ?>" /></td>
                </tr>
                <tr>
                  <td class="py-1">Pandora Password</td>
                  <td class="py-1">
                    <div class="d-flex gap-2 align-items-center">
                      <input type="password" class="form-control form-control-sm" name="pandora_password" id="er-pandora-password"
                             value="<?php echo $cfg["pandora"]["password"] !== "" ? "__unchanged__" : ""; ?>" />
                      <button type="button" class="er-btn er-btn-secondary" onclick="erTogglePassword()"><i class="fas fa-fw fa-eye"></i> Show</button>
                    </div>
                  </td>
                </tr>
                <tr>
                  <td class="py-1">Station ID</td>
                  <td class="py-1"><input type="text" class="form-control form-control-sm" name="pandora_stationId" value="<?php echo htmlspecialchars($cfg["pandora"]["stationId"]); ?>" /></td>
                </tr>
                <tr>
                  <td class="py-1">Station Name (label only)</td>
                  <td class="py-1"><input type="text" class="form-control form-control-sm" name="pandora_stationName" value="<?php echo htmlspecialchars($cfg["pandora"]["stationName"]); ?>" /></td>
                </tr>
              </table>
              <p class="small text-muted mt-2 mb-0">
                <i class="fas fa-fw fa-circle-info"></i>
                Station ID is the number from your Pandora station's URL. Pianobar
                prints available station IDs to the Encore Radio log on first login
                if you're not sure which to use.
              </p>
              </fieldset>
            </td>
          </tr>

          <tr id="er-siriusxm-section" style="display:none;">
            <td colspan="2" style="padding:8px;">
              <fieldset <?php echo $premiumUnlocked ? "" : "disabled"; ?> style="<?php echo $premiumUnlocked ? "" : "opacity:0.55;"; ?> border:0; padding:0; margin:0;">
              <?php if (!$premiumUnlocked): ?>
                <p class="small text-warning">
                  <i class="fas fa-fw fa-lock"></i>
                  Your 10-hour trial is used up - enter a license key below to keep using SiriusXM.
                </p>
              <?php endif; ?>
              <?php if (!$aiosxmInstalled): ?>
                <p class="text-danger">
                  <i class="fas fa-fw fa-triangle-exclamation"></i>
                  The SiriusXM backend (aiosxm) isn't installed on this box - this
                  usually means the Python version isn't supported (SiriusXM needs
                  Python 3.12+, i.e. current FPP 10.x), or the install step failed.
                  Check the install log.
                  SiriusXM won't play until this is resolved.
                </p>
              <?php endif; ?>
              <p class="small text-warning mb-2">
                <i class="fas fa-fw fa-flask"></i>
                <strong>Alpha - use at your own risk.</strong>
                Requires your own active SiriusXM subscription.
                Please <a href="https://github.com/focusedonsound/fpp-EncoreRadio/issues" target="_blank">report any and all bugs here</a> - thank you!
              </p>
              <table style="width:100%; max-width:520px;">
                <tr>
                  <td class="py-1">SiriusXM Username / Email</td>
                  <td class="py-1"><input type="text" class="form-control form-control-sm" name="siriusxm_username" value="<?php echo htmlspecialchars($cfg["siriusxm"]["username"]); ?>" /></td>
                </tr>
                <tr>
                  <td class="py-1">SiriusXM Password</td>
                  <td class="py-1">
                    <div class="d-flex gap-2 align-items-center">
                      <input type="password" class="form-control form-control-sm" name="siriusxm_password" id="er-siriusxm-password"
                             value="<?php echo $cfg["siriusxm"]["password"] !== "" ? "__unchanged__" : ""; ?>" />
                      <button type="button" class="er-btn er-btn-secondary" onclick="erToggleSiriusxmPassword()"><i class="fas fa-fw fa-eye"></i> Show</button>
                    </div>
                  </td>
                </tr>
                <tr>
                  <td class="py-1">Sign-in</td>
                  <td class="py-1 small" id="er-siriusxm-login-status"></td>
                </tr>
                <tr>
                  <td class="py-1" style="vertical-align:top;">Browse Channels</td>
                  <td class="py-1">
                    <div class="d-flex flex-wrap gap-2 align-items-center mb-1">
                      <button type="button" class="er-btn er-btn-secondary er-btn-sm" id="er-siriusxm-load-btn" onclick="erLoadSiriusxmChannels()">
                        <i class="fas fa-fw fa-arrows-rotate"></i> <?php echo $sxmChannels ? "Reload channel list" : "Connect &amp; load channels"; ?>
                      </button>
                      <span class="small text-muted" id="er-siriusxm-load-status"><?php
                        if ($sxmChannels) {
                          echo count($sxmChannels) . " channels loaded";
                          if ($sxmChannelsFetchedAt) echo " (" . htmlspecialchars(date('M j, g:i a', $sxmChannelsFetchedAt)) . ")";
                        }
                      ?></span>
                    </div>
                    <input type="text" class="form-control form-control-sm mb-1" id="er-siriusxm-channel-filter"
                           placeholder="Filter by number or name..." oninput="erFilterSiriusxmChannels()"
                           style="max-width:420px; <?php echo $sxmChannels ? "" : "display:none;"; ?>" />
                    <select class="form-select form-select-sm" id="er-siriusxm-channel-picker" size="8"
                            onchange="erPickSiriusxmChannel()"
                            style="max-width:420px; <?php echo $sxmChannels ? "" : "display:none;"; ?>">
                      <?php
                        // Group the lineup by SiriusXM's own genre/category
                        // string (Holiday, Rock, Pop, ...) into <optgroup>s.
                        // Channels without a genre fall under "Other", kept
                        // last. Within a group the loader's channel-number
                        // order is preserved.
                        $sxmByGenre = [];
                        foreach ($sxmChannels as $c) {
                          $g = trim((string)($c["genre"] ?? ""));
                          if ($g === "") $g = "Other";
                          $sxmByGenre[$g][] = $c;
                        }
                        uksort($sxmByGenre, function ($a, $b) {
                          if ($a === "Other") return 1;
                          if ($b === "Other") return -1;
                          return strcasecmp($a, $b);
                        });
                      ?>
                      <?php foreach ($sxmByGenre as $genre => $chans): ?>
                        <optgroup label="<?php echo htmlspecialchars($genre); ?>">
                          <?php foreach ($chans as $c): ?>
                            <?php
                              $num = (isset($c["number"]) && $c["number"] !== null) ? (string)$c["number"] : "";
                              $nm  = (string)($c["name"] ?? "");
                              $lbl = ($num !== "" ? $num . " - " : "") . $nm;
                              $search = strtolower(trim($num . " " . $nm . " " . (string)($c["shortName"] ?? "") . " " . $genre));
                            ?>
                            <option value="<?php echo htmlspecialchars($num !== "" ? $num : $nm); ?>"
                                    data-name="<?php echo htmlspecialchars($nm); ?>"
                                    data-search="<?php echo htmlspecialchars($search); ?>"><?php
                              echo htmlspecialchars($lbl);
                              echo !empty($c["unentitled"]) ? " (not in your plan)" : "";
                            ?></option>
                          <?php endforeach; ?>
                        </optgroup>
                      <?php endforeach; ?>
                    </select>
                  </td>
                </tr>
                <tr>
                  <td class="py-1">Channel</td>
                  <td class="py-1"><input type="text" class="form-control form-control-sm" id="er-siriusxm-channel" name="siriusxm_channel" placeholder="e.g. 2  (or a name like SiriusXM Hits 1)" value="<?php echo htmlspecialchars($cfg["siriusxm"]["channel"]); ?>" /></td>
                </tr>
                <tr>
                  <td class="py-1">Channel Name (label only)</td>
                  <td class="py-1"><input type="text" class="form-control form-control-sm" id="er-siriusxm-channelName" name="siriusxm_channelName" value="<?php echo htmlspecialchars($cfg["siriusxm"]["channelName"]); ?>" /></td>
                </tr>
                <tr>
                  <td class="py-1">Audio Quality</td>
                  <td class="py-1">
                    <select class="form-select form-select-sm" name="siriusxm_bitrate">
                      <?php foreach (["256k" => "High (256k)", "128k" => "Standard (128k)", "96k" => "Low (96k)", "64k" => "Data Saver (64k)", "32k" => "Minimal (32k)"] as $bv => $bl): ?>
                        <option value="<?php echo $bv; ?>" <?php echo ($cfg["siriusxm"]["bitrate"] === $bv) ? "selected" : ""; ?>><?php echo $bl; ?></option>
                      <?php endforeach; ?>
                    </select>
                  </td>
                </tr>
                <tr>
                  <td class="py-1" style="vertical-align:top;">Keep Alive<br><span class="small text-muted">(overnight)</span></td>
                  <td class="py-1">
                    <div class="form-check mb-1">
                      <input class="form-check-input" type="checkbox" value="1"
                             id="er-siriusxm-keepalive-enabled" name="siriusxm_keepalive_enabled"
                             onchange="document.getElementById('er-siriusxm-keepalive-interval-wrap').style.display = this.checked ? '' : 'none';"
                             <?php echo !empty($cfg["siriusxm"]["keepalive"]["enabled"]) ? "checked" : ""; ?> />
                      <label class="form-check-label" for="er-siriusxm-keepalive-enabled">
                        Auto re-tune to avoid SiriusXM's idle timeout
                      </label>
                    </div>
                    <div id="er-siriusxm-keepalive-interval-wrap"
                         style="<?php echo !empty($cfg["siriusxm"]["keepalive"]["enabled"]) ? "" : "display:none;"; ?>">
                      <div class="d-flex align-items-center gap-2">
                        <span class="small text-muted">Every</span>
                        <input type="number" class="form-control form-control-sm" style="width:5.5em;"
                               name="siriusxm_keepalive_intervalMinutes" min="15" max="230" step="5"
                               value="<?php echo (int)$cfg["siriusxm"]["keepalive"]["intervalMinutes"]; ?>" />
                        <span class="small text-muted">minutes</span>
                      </div>
                    </div>
                    <p class="small text-muted mb-0 mt-1">
                      SiriusXM interrupts any stream left playing for ~4&nbsp;hours with an
                      <em>&ldquo;Are you still there?&rdquo;</em> prompt. This briefly re-tunes
                      before then (a ~1&ndash;2&nbsp;second gap) so unattended music keeps playing
                      overnight. Leave at 180.
                    </p>
                  </td>
                </tr>
              </table>
              <input type="hidden" name="siriusxm_proxyPort" value="<?php echo (int)$cfg["siriusxm"]["proxyPort"]; ?>" />
              <p class="small text-muted mt-2 mb-0">
                <i class="fas fa-fw fa-circle-info"></i>
                Use <strong>Browse Channels</strong> above to load your lineup and
                pick a channel, or just type a <strong>channel number</strong> (as
                shown in the SiriusXM app) or name directly. Loading the list signs
                in to SiriusXM, so enter your username and password and click
                <strong>Save</strong> first.
              </p>
              <!-- d-flex on an inner wrapper, not the toggled outer div: Bootstrap's
                   d-flex is display:flex !important and would override the JS
                   box.style.display='none' below, leaving this line stuck on screen
                   even when nothing is playing. See the schedule banners above. -->
              <div id="er-siriusxm-nowplaying" class="alert alert-secondary py-2 px-3 mt-2 mb-0" style="display:none;">
                <div class="d-flex align-items-center gap-2">
                  <i class="fas fa-fw fa-music"></i>
                  <span><span class="text-muted">Now playing:</span> <strong id="er-siriusxm-np-text"></strong></span>
                </div>
              </div>
              </fieldset>
            </td>
          </tr>

          <tr id="er-spotify-section" style="display:none;">
            <td colspan="2" style="padding:8px;">
              <fieldset <?php echo $premiumUnlocked ? "" : "disabled"; ?> style="<?php echo $premiumUnlocked ? "" : "opacity:0.55;"; ?> border:0; padding:0; margin:0;">
              <?php if (!$premiumUnlocked): ?>
                <p class="small text-warning">
                  <i class="fas fa-fw fa-lock"></i>
                  Your 10-hour trial is used up - enter a license key below to keep using Spotify.
                </p>
              <?php endif; ?>
              <?php if (!$raspotifyInstalled): ?>
                <p class="text-danger">
                  <i class="fas fa-fw fa-triangle-exclamation"></i>
                  Raspotify (the Spotify Connect client this plugin uses) wasn't
                  installed successfully - check the install log. Your device's
                  processor architecture may not be supported.
                </p>
              <?php endif; ?>

              <p class="small text-muted">
                Spotify needs two separate one-time setup steps:
                <strong>1)</strong> connect your own Spotify Developer App below (so
                Encore Radio can search your playlists and start playback), and
                <strong>2)</strong> pair this device once via your phone's Spotify
                app on the same network (open Spotify, tap the device/Connect icon,
                and select
                "<code><?php echo htmlspecialchars($cfg["spotify"]["deviceName"] ?: '(set after install)'); ?></code>").
                Neither step is needed again after that.
              </p>

              <table style="width:100%; max-width:600px;">
                <tr>
                  <td class="py-1">Spotify Client ID</td>
                  <td class="py-1"><input type="text" class="form-control form-control-sm" name="spotify_clientId" value="<?php echo htmlspecialchars($cfg["spotify"]["clientId"]); ?>" /></td>
                </tr>
                <tr>
                  <td class="py-1">Spotify Client Secret</td>
                  <td class="py-1">
                    <div class="d-flex gap-2 align-items-center">
                      <input type="password" class="form-control form-control-sm" name="spotify_clientSecret" id="er-spotify-secret"
                             value="<?php echo $cfg["spotify"]["clientSecret"] !== "" ? "__unchanged__" : ""; ?>" />
                      <button type="button" class="er-btn er-btn-secondary" onclick="erToggleSpotifySecret()"><i class="fas fa-fw fa-eye"></i> Show</button>
                    </div>
                  </td>
                </tr>
              </table>
              <p class="small text-muted">
                Create a free app at
                <a href="https://developer.spotify.com/dashboard" target="_blank">developer.spotify.com/dashboard</a>,
                then add this exact Redirect URI to it (the same fixed URL
                for every Encore Radio install - Spotify requires HTTPS,
                which this box's own local address can't provide):
                <code>https://encoreradio-license.nscilingo.workers.dev/spotify/callback</code>
              </p>

              <div class="d-flex align-items-center gap-2 mt-2 mb-2 flex-wrap">
                <button type="button" class="er-btn" onclick="erSave().then(erConnectSpotify)">
                  <i class="fas fa-fw fa-link"></i> Save &amp; Connect to Spotify
                </button>
                <span class="er-pill" style="background-color:<?php echo $spotifyConnected ? 'var(--bs-success, #198754)' : 'var(--bs-secondary, #6c757d)'; ?>;">
                  <i class="fas fa-fw fa-circle fa-2xs"></i>
                  <?php echo $spotifyConnected ? "Connected" : "Not connected yet"; ?>
                </span>
              </div>

              <?php if ($spotifyConnected): ?>
                <div class="d-flex gap-2 flex-wrap align-items-center">
                  <input type="text" id="er-spotify-search" class="form-control form-control-sm" placeholder="Search playlists (yours or public)..." style="width:100%; max-width:320px;" />
                  <button type="button" class="er-btn" onclick="erSearchSpotify()"><i class="fas fa-fw fa-magnifying-glass"></i> Search</button>
                </div>
                <div class="d-flex gap-2 flex-wrap align-items-center mt-2">
                  <input type="text" id="er-spotify-link" class="form-control form-control-sm" placeholder="...or paste a playlist link (open.spotify.com/playlist/...)" style="width:100%; max-width:400px;" />
                  <button type="button" class="er-btn er-btn-secondary" onclick="erUseSpotifyLink()"><i class="fas fa-fw fa-link"></i> Use Link</button>
                </div>
                <div id="er-spotify-results" class="mt-2"></div>
                <div class="mt-2">
                  Selected playlist: <strong id="er-spotify-selected-name"><?php echo htmlspecialchars($cfg["spotify"]["playlistName"]); ?></strong>
                </div>
              <?php endif; ?>
              <input type="hidden" name="spotify_playlistUri" id="er-spotify-playlistUri" value="<?php echo htmlspecialchars($cfg["spotify"]["playlistUri"]); ?>" />
              <input type="hidden" name="spotify_playlistName" id="er-spotify-playlistName" value="<?php echo htmlspecialchars($cfg["spotify"]["playlistName"]); ?>" />
              </fieldset>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </div>

  <div class="fppTableWrapper fppTableWrapperAsTable mb-3" id="er-fieldset-volume">
    <div class="fppTableContents">
      <table class="fppSelectableRowTable" style="width:100%;">
        <thead>
          <tr><th style="padding:8px;"><i class="fas fa-fw fa-volume-high"></i> Volume</th></tr>
        </thead>
        <tbody>
          <tr>
            <td style="padding:8px;">
              <input type="range" class="form-range" style="max-width:400px;" name="volume" id="er-volume" min="0" max="100" step="1"
                     value="<?php echo (int)$cfg["volume"]; ?>"
                     oninput="erVolumeInput(event)" onchange="event.stopPropagation()" />
              <span id="er-volume-label"><?php echo (int)$cfg["volume"]; ?></span>%
              <div class="form-check mt-2">
                <input class="form-check-input" type="checkbox" name="audioNormalize" id="er-audio-normalize" value="1" <?php echo $cfg["audioNormalize"] ? "checked" : ""; ?> onchange="erMarkDirty()" />
                <label class="form-check-label small" for="er-audio-normalize">
                  Normalize loudness across stations (evens out volume differences between stations/streams; uses a bit more CPU). Takes effect on the next Start or station switch - click Save, then restart playback.
                </label>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </div>

  <div class="mb-3">
    <button type="button" class="er-btn er-btn-success" onclick="erSave()"><i class="fas fa-fw fa-floppy-disk"></i> Save</button>
    <button type="button" class="er-btn" onclick="erStart()"><i class="fas fa-fw fa-play"></i> Start Now</button>
    <button type="button" class="er-btn er-btn-secondary" onclick="erStop()"><i class="fas fa-fw fa-stop"></i> Stop</button>
    <span class="small text-muted ms-1">(saves and applies everything below too, not just Source)</span>
  </div>

  <div class="fppTableWrapper fppTableWrapperAsTable mb-3" id="er-fieldset-announce">
    <div class="fppTableContents">
      <table class="fppSelectableRowTable" style="width:100%;">
        <thead>
          <tr><th colspan="2" style="padding:8px;"><i class="fas fa-fw fa-bullhorn"></i> Announcements</th></tr>
        </thead>
        <tbody>
          <?php if (!$aaInstalled): ?>
            <tr><td colspan="2" style="padding:8px;">
              <p class="text-muted mb-0">
                <i class="fas fa-fw fa-circle-info"></i>
                Scheduled announcements aren't available - they require the
                <a href="https://github.com/focusedonsound/fpp-AnnouncementAssistant" target="_blank" rel="noopener noreferrer">Announcement Assistant</a>
                plugin to be installed first (any other Play/Stop-compatible
                announcement plugin works too). Find it under
                <a href="plugins.php">Content Setup &gt; Plugin Manager</a>.
              </p>
            </td></tr>
          <?php else: ?>
            <tr><td colspan="2" style="padding:8px;">
              <div class="form-check">
                <input class="form-check-input" type="checkbox" name="announce_enabled" id="er-announce-enabled" value="1" <?php echo $cfg["announce"]["enabled"] ? "checked" : ""; ?> />
                <label class="form-check-label" for="er-announce-enabled">Play an Announcement Assistant slot during after-hours playback</label>
              </div>
            </td></tr>
            <tr>
              <td class="py-1 er-label-cell" style="padding:8px; width:160px;">Slot</td>
              <td class="py-1" style="padding:8px;">
                <select name="announce_slot" class="form-control form-control-sm" style="max-width:320px;">
                  <option value="">-- select --</option>
                  <?php foreach ($aaSlots as $slot): ?>
                    <option value="<?php echo $slot["index"]; ?>" <?php echo ((string)$cfg["announce"]["slot"] === (string)$slot["index"]) ? "selected" : ""; ?>>
                      <?php echo htmlspecialchars($slot["label"]); ?>
                    </option>
                  <?php endforeach; ?>
                </select>
              </td>
            </tr>
            <tr>
              <td class="py-1" style="padding:8px;">Timing</td>
              <td class="py-1" style="padding:8px;">
                <div class="d-flex gap-3 flex-wrap">
                  <div class="form-check">
                    <input class="form-check-input" type="radio" name="announce_mode" id="er-announce-mode-cadence" value="cadence" <?php echo $cfg["announce"]["mode"] === "cadence" ? "checked" : ""; ?> onclick="erShowAnnounceMode()" />
                    <label class="form-check-label" for="er-announce-mode-cadence">Every N minutes</label>
                  </div>
                  <div class="form-check">
                    <input class="form-check-input" type="radio" name="announce_mode" id="er-announce-mode-times" value="times" <?php echo $cfg["announce"]["mode"] === "times" ? "checked" : ""; ?> onclick="erShowAnnounceMode()" />
                    <label class="form-check-label" for="er-announce-mode-times">Specific times</label>
                  </div>
                </div>
              </td>
            </tr>
            <tr id="er-announce-cadence-row">
              <td class="py-1" style="padding:8px;">Every</td>
              <td class="py-1" style="padding:8px;">
                <div class="input-group input-group-sm" style="max-width:160px;">
                  <input type="number" class="form-control form-control-sm" name="announce_cadenceMinutes" min="1" step="1" value="<?php echo (int)$cfg["announce"]["cadenceMinutes"]; ?>" />
                  <span class="input-group-text">minutes</span>
                </div>
              </td>
            </tr>
            <tr id="er-announce-times-row">
              <td class="py-1" style="padding:8px;">Times (24h)</td>
              <td class="py-1" style="padding:8px;">
                <textarea name="announce_times" class="form-control form-control-sm" rows="3" style="max-width:320px;"
                          placeholder="One per line, e.g. 22:15&#10;23:00&#10;23:45"><?php echo htmlspecialchars(implode("\n", $cfg["announce"]["times"])); ?></textarea>
              </td>
            </tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>

  <div class="fppTableWrapper fppTableWrapperAsTable mb-3" id="er-fieldset-rotation">
    <div class="fppTableContents">
      <fieldset <?php echo $premiumUnlocked ? "" : "disabled"; ?> style="<?php echo $premiumUnlocked ? "" : "opacity:0.55;"; ?> border:0; padding:0; margin:0;">
      <table class="fppSelectableRowTable" style="width:100%;">
        <thead>
          <tr><th colspan="2" style="padding:8px;"><i class="fas fa-fw fa-clock-rotate-left"></i> Source Rotation (Premium)</th></tr>
        </thead>
        <tbody>
          <?php if (!$premiumUnlocked): ?>
          <tr><td colspan="2" style="padding:8px;">
            <p class="small text-warning mb-0">
              <i class="fas fa-fw fa-lock"></i>
              Your 10-hour trial is used up - enter a license key below to keep using Source Rotation.
            </p>
          </td></tr>
          <?php endif; ?>
          <tr><td colspan="2" style="padding:8px;">
            <div class="form-check">
              <input class="form-check-input" type="checkbox" name="rotation_enabled" id="er-rotation-enabled" value="1" <?php echo $cfg["rotation"]["enabled"] ? "checked" : ""; ?> />
              <label class="form-check-label" for="er-rotation-enabled">Play a different source depending on the day/time, instead of always the one picked in Source above</label>
            </div>
            <p class="small text-muted mt-2 mb-0">
              <i class="fas fa-fw fa-circle-info"></i>
              Each row plays its chosen source during the checked days and
              time window. An end time earlier than the start time wraps
              past midnight (e.g. 22:00-06:00). If no row matches right
              now, the Source picked above plays instead.
            </p>
          </td></tr>
          <tr><td colspan="2" style="padding:8px;">
            <div id="er-rotation-rows"></div>
            <button type="button" class="er-btn er-btn-secondary mt-2" onclick="erAddRotationRow()"><i class="fas fa-fw fa-plus"></i> Add Rotation Entry</button>
            <input type="hidden" name="rotation_entries_json" id="er-rotation-json" />
          </td></tr>
        </tbody>
      </table>
      </fieldset>
    </div>
  </div>

  <div class="fppTableWrapper fppTableWrapperAsTable mb-3" id="er-fieldset-fallback">
    <div class="fppTableContents">
      <table class="fppSelectableRowTable" style="width:100%;">
        <thead>
          <tr><th colspan="2" style="padding:8px;"><i class="fas fa-fw fa-shield-halved"></i> Source Fallback <span class="text-muted small">- free</span></th></tr>
        </thead>
        <tbody>
          <tr><td colspan="2" style="padding:8px;">
            <div class="form-check">
              <input class="form-check-input" type="checkbox" name="fallback_enabled" id="er-fallback-enabled" value="1" <?php echo $cfg["fallback"]["enabled"] ? "checked" : ""; ?> />
              <label class="form-check-label" for="er-fallback-enabled">If a source fails to start (or dies mid-play), automatically try the next one in this order</label>
            </div>
            <p class="small text-muted mt-2 mb-0">
              <i class="fas fa-fw fa-circle-info"></i>
              Checked roughly every 30 seconds. Put Network Share or TuneIn
              last as a guaranteed backstop, since neither depends on an
              external account being reachable.
            </p>
          </td></tr>
          <?php
            $sourceLabels = [
              "" => "-- none --",
              "customstream" => "Internet Radio (URL)",
              "netshare" => "Network Share",
              "tunein" => "TuneIn",
              "pandora" => "Pandora",
              "siriusxm" => "SiriusXM",
              "spotify" => "Spotify",
            ];
            $chain = $cfg["fallback"]["chain"];
          ?>
          <?php for ($i = 1; $i <= 5; $i++): $picked = $chain[$i - 1] ?? ""; ?>
            <tr>
              <td class="py-1 er-label-cell" style="padding:8px; width:160px;">Priority <?php echo $i; ?></td>
              <td class="py-1" style="padding:8px;">
                <select name="fallback_priority_<?php echo $i; ?>" class="form-control form-control-sm" style="max-width:280px;">
                  <?php foreach ($sourceLabels as $val => $label): ?>
                    <option value="<?php echo htmlspecialchars($val); ?>" <?php echo $picked === $val ? "selected" : ""; ?>><?php echo htmlspecialchars($label); ?></option>
                  <?php endforeach; ?>
                </select>
              </td>
            </tr>
          <?php endfor; ?>
        </tbody>
      </table>
    </div>
  </div>

  <div class="fppTableWrapper fppTableWrapperAsTable mb-3" id="er-fieldset-rds" style="opacity:0.6;">
    <div class="fppTableContents">
      <table class="fppSelectableRowTable" style="width:100%;">
        <thead>
          <tr><th style="padding:8px;"><i class="fas fa-fw fa-tower-broadcast"></i> RDS Now-Playing (Premium) <span class="er-pill" style="background-color:var(--bs-secondary, #6c757d);">Coming Soon</span></th></tr>
        </thead>
        <tbody>
          <tr><td style="padding:8px;">
            <p class="small text-muted mb-0">
              <i class="fas fa-fw fa-circle-info"></i>
              Broadcasts the currently playing track/station to your FM
              transmitter's RDS display, the same way a real radio station
              does. There's no single standard protocol across FM
              transmitter hardware, so this needs a transmitter-model
              picker (VAST vastfmt, EDM, etc.) rather than one fixed
              integration - planned, not built yet.
            </p>
          </td></tr>
        </tbody>
      </table>
    </div>
  </div>

  <div class="fppTableWrapper fppTableWrapperAsTable mb-3" id="er-fieldset-license">
    <div class="fppTableContents">
      <table class="fppSelectableRowTable" style="width:100%;">
        <thead>
          <tr><th colspan="2" style="padding:8px;"><i class="fas fa-fw fa-key"></i> License (Premium)</th></tr>
        </thead>
        <tbody>
          <tr><td colspan="2" style="padding:8px;">
            <?php if ($hasLicenseKey): ?>
              <p class="mb-1">License key on file. Premium features (Pandora, SiriusXM, Spotify, Source Rotation) are unlocked.</p>
              <p class="mb-0 small" id="er-license-status"></p>
            <?php else: ?>
              <p class="mb-0">
                <strong><?php echo $trialHoursRemaining; ?> premium hours remaining</strong>
                out of a 10-hour trial (only counts while Pandora or Spotify are
                actually playing - TuneIn is always free and doesn't use any of
                this).
              </p>
            <?php endif; ?>
          </td></tr>
          <tr>
            <td class="py-1 er-label-cell" style="padding:8px; width:160px;">License Key</td>
            <td class="py-1" style="padding:8px;">
              <div class="d-flex gap-2 align-items-center">
                <input type="password" class="form-control form-control-sm" name="license_key" id="er-license-key" style="max-width:320px;"
                       autocomplete="off" spellcheck="false" value="<?php echo htmlspecialchars($cfg["license"]["key"]); ?>" />
                <button type="button" class="er-btn er-btn-secondary" id="er-license-key-toggle" onclick="erToggleLicenseKey()"><i class="fas fa-fw fa-eye"></i> Show</button>
              </div>
            </td>
          </tr>
          <tr><td colspan="2" style="padding:8px;">
            <button type="button" class="er-btn" onclick="erSaveKey()">
              <i class="fas fa-fw fa-floppy-disk"></i> Save Key
            </button>
            <?php if ($hasLicenseKey): ?>
              <button type="button" class="er-btn" onclick="erRemoveKey()">Remove Key</button>
            <?php endif; ?>
            <a class="small ms-2" href="https://encoreradio-license.nscilingo.workers.dev/recover" target="_blank" rel="noopener">Lost your key?</a>
            <p class="small text-muted mt-2 mb-0">
              Paste your license key here once you have one.
              <i class="fas fa-fw fa-bell"></i>
              <a href="https://www.christmasinboontontwp.com/encore-radio-signup" target="_blank" rel="noopener">Sign up</a>
              for an email reminder before your trial runs out - optional.
            </p>
          </td></tr>
        </tbody>
      </table>
    </div>
  </div>

  <div id="er-save" class="mb-3">
    <button type="button" class="er-btn er-btn-success" onclick="erSave()"><i class="fas fa-fw fa-floppy-disk"></i> Save</button>
    <button type="button" class="er-btn" onclick="erStart()"><i class="fas fa-fw fa-play"></i> Start Now</button>
    <button type="button" class="er-btn er-btn-secondary" onclick="erStop()"><i class="fas fa-fw fa-stop"></i> Stop</button>
    <span id="erStatus" class="ms-2"></span>
  </div>
</fieldset>
</form>

<script>
  const ER_PLUGIN_BASE =
    (typeof pluginBase !== 'undefined' && pluginBase)
      ? pluginBase
      : 'plugin.php?plugin=fpp-EncoreRadio&';
  const ER_BASE = ER_PLUGIN_BASE + 'nopage=1&page=';

  function erUrl(rel) {
    return ER_BASE + 'www/' + rel;
  }

  async function erReadJson(res) {
    const text = await res.text();
    try { return JSON.parse(text); }
    catch (e) {
      return { status: "ERROR", message: "Non-JSON response (wrong URL). First 200 chars:\n" + text.slice(0, 200) };
    }
  }

  function erSetStatus(msg) {
    const el = document.getElementById('erStatus');
    if (el) el.textContent = msg || "";
  }

  function erShowSourceSection() {
    const source = document.querySelector('input[name="source"]:checked');
    const val = source ? source.value : "";
    document.getElementById('er-customstream-section').style.display = (val === 'customstream') ? 'table-row' : 'none';
    document.getElementById('er-netshare-section').style.display = (val === 'netshare') ? 'table-row' : 'none';
    document.getElementById('er-tunein-section').style.display = (val === 'tunein') ? 'table-row' : 'none';
    document.getElementById('er-pandora-section').style.display = (val === 'pandora') ? 'table-row' : 'none';
    document.getElementById('er-siriusxm-section').style.display = (val === 'siriusxm') ? 'table-row' : 'none';
    document.getElementById('er-spotify-section').style.display = (val === 'spotify') ? 'table-row' : 'none';
  }
  document.querySelectorAll('input[name="source"]').forEach(function (el) {
    el.addEventListener('change', erShowSourceSection);
  });
  erShowSourceSection();

  function erToggleNetsharePassword() {
    const el = document.getElementById('er-netshare-password');
    if (el.value === '__unchanged__') el.value = '';
    el.type = (el.type === 'password') ? 'text' : 'password';
  }

  function erToggleSpotifySecret() {
    const el = document.getElementById('er-spotify-secret');
    if (el.value === '__unchanged__') el.value = '';
    el.type = (el.type === 'password') ? 'text' : 'password';
  }

  function erConnectSpotify() {
    window.location.href = erUrl('spotify_auth.php');
  }

  async function erSearchSpotify() {
    const q = document.getElementById('er-spotify-search').value.trim();
    const resultsDiv = document.getElementById('er-spotify-results');
    resultsDiv.innerHTML = 'Searching...';

    const res = await fetch(erUrl('search_spotify.php') + '&q=' + encodeURIComponent(q), { cache: 'no-store' });
    const j = await erReadJson(res);
    if (j.status !== 'OK' || !j.results || !j.results.length) {
      resultsDiv.innerHTML = j.message || 'No playlists found.';
      return;
    }

    resultsDiv.innerHTML = j.message ? ('<div class="small text-muted mb-1">' + j.message + '</div>') : '';
    j.results.forEach(function (pl) {
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'er-btn';
      btn.style.display = 'block';
      btn.style.margin = '4px 0';
      btn.textContent = (pl.mine ? '★ ' : '') + pl.name + ' (' + pl.trackCount + ' tracks)';
      btn.onclick = function () {
        document.getElementById('er-spotify-playlistUri').value = pl.uri;
        document.getElementById('er-spotify-playlistName').value = pl.name;
        document.getElementById('er-spotify-selected-name').textContent = pl.name;
      };
      resultsDiv.appendChild(btn);
    });
  }

  async function erUseSpotifyLink() {
    const input = document.getElementById('er-spotify-link');
    const link = input.value.trim();
    const resultsDiv = document.getElementById('er-spotify-results');
    if (!link) { resultsDiv.innerHTML = 'Paste a playlist link first.'; return; }
    resultsDiv.innerHTML = 'Looking up...';

    const res = await fetch(erUrl('spotify_playlist_lookup.php') + '&url=' + encodeURIComponent(link), { cache: 'no-store' });
    const j = await erReadJson(res);
    if (j.status !== 'OK') {
      resultsDiv.innerHTML = j.message || 'Could not look up that playlist.';
      return;
    }
    document.getElementById('er-spotify-playlistUri').value = j.uri;
    document.getElementById('er-spotify-playlistName').value = j.name;
    document.getElementById('er-spotify-selected-name').textContent = j.name;
    resultsDiv.innerHTML = '';
    const found = document.createElement('div');
    found.className = 'small';
    found.style.color = 'var(--bs-success, #198754)';
    found.innerHTML = '<i class="fas fa-fw fa-circle-check"></i> ';
    found.appendChild(document.createTextNode('Found "' + j.name + '" (' + j.trackCount + ' tracks) - selected below.'));
    resultsDiv.appendChild(found);
    input.value = '';
  }

  // --- Source Rotation (premium) --------------------------------------
  var erRotationEntries = <?php echo json_encode($cfg["rotation"]["entries"], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
  var ER_ROTATION_DAYS = [
    ['mon', 'M'], ['tue', 'T'], ['wed', 'W'], ['thu', 'T'], ['fri', 'F'], ['sat', 'S'], ['sun', 'S']
  ];
  var ER_ROTATION_SOURCES = [
    ['customstream', 'Internet Radio (URL)'], ['netshare', 'Network Share'],
    ['tunein', 'TuneIn'], ['pandora', 'Pandora'], ['siriusxm', 'SiriusXM'], ['spotify', 'Spotify']
  ];

  function erRenderRotationRows() {
    var container = document.getElementById('er-rotation-rows');
    container.innerHTML = '';
    erRotationEntries.forEach(function (entry, idx) {
      var row = document.createElement('div');
      row.className = 'd-flex gap-2 flex-wrap align-items-center mb-2 pb-2';
      row.style.borderBottom = '1px solid rgba(128,128,128,0.25)';

      var daysWrap = document.createElement('div');
      daysWrap.className = 'd-flex gap-1';
      ER_ROTATION_DAYS.forEach(function (d) {
        var lbl = document.createElement('label');
        lbl.className = 'small text-center';
        lbl.style.width = '20px';
        lbl.title = d[0];
        var cb = document.createElement('input');
        cb.type = 'checkbox';
        cb.checked = entry.days.indexOf(d[0]) !== -1;
        cb.onchange = function () {
          var i = entry.days.indexOf(d[0]);
          if (cb.checked && i === -1) entry.days.push(d[0]);
          else if (!cb.checked && i !== -1) entry.days.splice(i, 1);
        };
        lbl.appendChild(document.createElement('br'));
        lbl.insertBefore(cb, lbl.firstChild);
        lbl.appendChild(document.createTextNode(d[1]));
        daysWrap.appendChild(lbl);
      });

      var startInput = document.createElement('input');
      startInput.type = 'time';
      startInput.className = 'form-control form-control-sm';
      startInput.style.width = '110px';
      startInput.value = entry.startTime || '22:00';
      startInput.onchange = function () { entry.startTime = startInput.value; };

      var toLabel = document.createElement('span');
      toLabel.className = 'small text-muted';
      toLabel.textContent = 'to';

      var endInput = document.createElement('input');
      endInput.type = 'time';
      endInput.className = 'form-control form-control-sm';
      endInput.style.width = '110px';
      endInput.value = entry.endTime || '23:00';
      endInput.onchange = function () { entry.endTime = endInput.value; };

      var sourceSelect = document.createElement('select');
      sourceSelect.className = 'form-control form-control-sm';
      sourceSelect.style.width = '180px';
      ER_ROTATION_SOURCES.forEach(function (s) {
        var opt = document.createElement('option');
        opt.value = s[0];
        opt.textContent = s[1];
        if (entry.source === s[0]) opt.selected = true;
        sourceSelect.appendChild(opt);
      });
      if (!entry.source) entry.source = ER_ROTATION_SOURCES[2][0]; // tunein
      sourceSelect.onchange = function () { entry.source = sourceSelect.value; };

      var removeBtn = document.createElement('button');
      removeBtn.type = 'button';
      removeBtn.className = 'er-btn er-btn-danger';
      removeBtn.innerHTML = '<i class="fas fa-fw fa-trash"></i>';
      removeBtn.onclick = function () {
        erRotationEntries.splice(idx, 1);
        erRenderRotationRows();
      };

      row.appendChild(daysWrap);
      row.appendChild(startInput);
      row.appendChild(toLabel);
      row.appendChild(endInput);
      row.appendChild(sourceSelect);
      row.appendChild(removeBtn);
      container.appendChild(row);
    });
  }

  function erAddRotationRow() {
    erRotationEntries.push({ days: [], startTime: '22:00', endTime: '23:00', source: 'tunein' });
    erRenderRotationRows();
  }

  erRenderRotationRows();

  // Saved Stations (free) - a little personal library of Internet Radio
  // URLs, independent of Rotation/Fallback (keyed off the five fixed
  // source *types* - never individual URLs). "Load" just copies a
  // saved entry's name/URL into the active fields above; Save then applies
  // it as normal, same as if it had been typed in by hand. This same list
  // also doubles as the automatic failover chain (see
  // scripts/er_customstream_watchdog.sh) - no separate config needed.
  var erCustomstreamSaved = <?php echo json_encode($cfg["customstream"]["saved"], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

  // Index being edited in the add/edit row below the list, or -1 when that
  // row is adding a new station.
  var erStationEditIdx = -1;

  // Names are what the "Encore Radio - Play Station" command picks by, so
  // they have to be unique (case-insensitively, same as the command's own
  // lookup). Double quotes are dropped: FPP's command editor writes each
  // dropdown value into a double-quoted HTML attribute.
  function erCleanStationName(name) {
    return (name || '').replace(/"/g, '').trim();
  }
  function erStationNameTaken(name, exceptIdx) {
    var want = name.toLowerCase();
    return erCustomstreamSaved.some(function (e, i) {
      return i !== exceptIdx && (e.name || e.streamUrl || '').toLowerCase() === want;
    });
  }

  function erStationButton(cls, html, title, onclick) {
    var b = document.createElement('button');
    b.type = 'button';
    b.className = 'er-btn er-btn-sm ' + cls;
    b.innerHTML = html;
    b.title = title;
    b.onclick = onclick;
    return b;
  }

  function erRenderCustomstreamSaved() {
    var container = document.getElementById('er-customstream-saved-rows');
    container.innerHTML = '';
    if (erCustomstreamSaved.length === 0) {
      var empty = document.createElement('div');
      empty.className = 'small text-muted';
      empty.textContent = 'No saved stations yet - add one below.';
      container.appendChild(empty);
      return;
    }
    var activeUrl = document.querySelector('input[name="customstream_streamUrl"]').value.trim();
    erCustomstreamSaved.forEach(function (entry, idx) {
      var row = document.createElement('div');
      row.className = 'd-flex flex-wrap gap-2 align-items-center mb-1';

      var label = document.createElement('div');
      label.style.flex = '1 1 14rem';
      var nameEl = document.createElement('div');
      nameEl.className = 'small fw-bold';
      nameEl.textContent = (idx + 1) + '. ' + (entry.name || entry.streamUrl) + (entry.streamUrl === activeUrl ? '  (active)' : '');
      var urlEl = document.createElement('div');
      urlEl.className = 'small text-muted text-break';
      urlEl.textContent = entry.streamUrl;
      label.appendChild(nameEl);
      label.appendChild(urlEl);
      row.appendChild(label);

      row.appendChild(erStationButton('er-btn-success', '<i class="fas fa-fw fa-play"></i>', 'Play this station now', function () {
        erPlayStation(entry);
      }));
      row.appendChild(erStationButton('', 'Make Active', 'Copy into the active station fields above', function () {
        document.querySelector('input[name="customstream_name"]').value = entry.name;
        document.querySelector('input[name="customstream_streamUrl"]').value = entry.streamUrl;
        erMarkDirty();
        erRenderCustomstreamSaved();
      }));
      row.appendChild(erStationButton('er-btn-secondary', '<i class="fas fa-fw fa-pen"></i>', 'Edit', function () {
        erStationEditIdx = idx;
        document.getElementById('er-station-new-name').value = entry.name;
        document.getElementById('er-station-new-url').value = entry.streamUrl;
        document.getElementById('er-station-add-btn').innerHTML = '<i class="fas fa-fw fa-check"></i> Update Station';
        document.getElementById('er-station-cancel-btn').style.display = '';
        document.getElementById('er-station-new-name').focus();
      }));
      var up = erStationButton('er-btn-secondary', '<i class="fas fa-fw fa-arrow-up"></i>', 'Move up (earlier in the failover order)', function () {
        erMoveStation(idx, -1);
      });
      up.disabled = (idx === 0);
      row.appendChild(up);
      var down = erStationButton('er-btn-secondary', '<i class="fas fa-fw fa-arrow-down"></i>', 'Move down', function () {
        erMoveStation(idx, 1);
      });
      down.disabled = (idx === erCustomstreamSaved.length - 1);
      row.appendChild(down);
      row.appendChild(erStationButton('er-btn-danger', '<i class="fas fa-fw fa-trash"></i>', 'Remove', function () {
        erCustomstreamSaved.splice(idx, 1);
        erCancelStationEdit();
        erRenderCustomstreamSaved();
        erMarkDirty();
      }));
      container.appendChild(row);
    });
  }

  function erMoveStation(idx, delta) {
    var to = idx + delta;
    if (to < 0 || to >= erCustomstreamSaved.length) return;
    var moved = erCustomstreamSaved.splice(idx, 1)[0];
    erCustomstreamSaved.splice(to, 0, moved);
    erCancelStationEdit();
    erRenderCustomstreamSaved();
    erMarkDirty();
  }

  function erCancelStationEdit() {
    erStationEditIdx = -1;
    document.getElementById('er-station-new-name').value = '';
    document.getElementById('er-station-new-url').value = '';
    document.getElementById('er-station-add-btn').innerHTML = '<i class="fas fa-fw fa-plus"></i> Add Station';
    document.getElementById('er-station-cancel-btn').style.display = 'none';
  }

  // Shared by the add/edit row and "Save Current as a Station"; returns
  // false (with a status message) if the entry can't be stored.
  function erStoreStation(name, url, editIdx) {
    url = (url || '').trim();
    if (!/^https?:\/\//i.test(url)) { erSetStatus('Enter a Stream URL starting with http:// or https://'); return false; }
    name = erCleanStationName(name) || url;
    if (erStationNameTaken(name, editIdx)) { erSetStatus('A station named "' + name + '" already exists - pick a different name.'); return false; }
    if (editIdx >= 0) {
      erCustomstreamSaved[editIdx] = { name: name, streamUrl: url };
    } else {
      erCustomstreamSaved.push({ name: name, streamUrl: url });
    }
    erRenderCustomstreamSaved();
    erMarkDirty();
    erSetStatus('Station "' + name + '" ' + (editIdx >= 0 ? 'updated' : 'added') + ' - click Save to keep it.');
    return true;
  }

  function erAddOrUpdateStation() {
    var ok = erStoreStation(document.getElementById('er-station-new-name').value,
                            document.getElementById('er-station-new-url').value,
                            erStationEditIdx);
    if (ok) erCancelStationEdit();
  }

  function erSaveCurrentStation() {
    erStoreStation(document.querySelector('input[name="customstream_name"]').value,
                   document.querySelector('input[name="customstream_streamUrl"]').value,
                   -1);
  }

  // Same path the Scheduler uses: FPP's "Encore Radio - Play Station"
  // command. Saves first, since the command looks the name up in the
  // saved config on disk, not in this page.
  async function erPlayStation(entry) {
    const name = entry.name || entry.streamUrl;
    const saveResult = await erSave();
    if (saveResult.status && saveResult.status !== 'OK') {
      erSetStatus("Not started - save failed: " + (saveResult.message || saveResult.status));
      return;
    }
    erSetStatus('Starting "' + name + '" - some stations connect in a few seconds, others take longer...');
    const res = await fetch('/api/command/' + encodeURIComponent('Encore Radio - Play Station'), {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify([name]),
      cache: 'no-store'
    });
    if (!res.ok) {
      erSetStatus('Error: could not dispatch Play Station (HTTP ' + res.status + ')');
      return;
    }
    // The command made this the active station on disk - mirror that here
    // so a later Save doesn't quietly switch it back.
    document.querySelector('input[name="customstream_name"]').value = entry.name;
    document.querySelector('input[name="customstream_streamUrl"]').value = entry.streamUrl;
    const result = await erCheckPlaybackState(true);
    erSetStatus(result.ok ? ('Playing: ' + name) : "Still not showing as active after 40s - this station may be slow or unreachable right now. Check plugin-fpp-EncoreRadio.log.");
    erRenderCustomstreamSaved();
  }

  ['er-station-new-name', 'er-station-new-url'].forEach(function (id) {
    document.getElementById(id).addEventListener('keydown', function (ev) {
      if (ev.key === 'Enter') { ev.preventDefault(); erAddOrUpdateStation(); }
    });
  });

  erRenderCustomstreamSaved();

  function erShowAnnounceMode() {
    const mode = document.querySelector('input[name="announce_mode"]:checked');
    const val = mode ? mode.value : "cadence";
    const cadenceRow = document.getElementById('er-announce-cadence-row');
    const timesRow = document.getElementById('er-announce-times-row');
    if (cadenceRow) cadenceRow.style.display = (val === 'cadence') ? 'table-row' : 'none';
    if (timesRow) timesRow.style.display = (val === 'times') ? 'table-row' : 'none';
  }
  erShowAnnounceMode();

  function erTogglePassword() {
    const el = document.getElementById('er-pandora-password');
    if (el.value === '__unchanged__') el.value = '';
    el.type = (el.type === 'password') ? 'text' : 'password';
  }

  // --- Connection / license status lines -------------------------------
  const ER_LICENSE_STATUS = <?php echo json_encode($licenseStatus); ?>;
  const ER_SXM_LOGIN = <?php echo json_encode($sxmLogin); ?>;
  const ER_HAS_LICENSE_KEY = <?php echo $hasLicenseKey ? "true" : "false"; ?>;

  function erWhen(at) {
    if (!at) return '';
    const d = new Date(at * 1000);
    if (Date.now() - d.getTime() < 90 * 1000) return 'just now';
    return d.toLocaleString([], { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
  }

  // icon: 'ok' | 'bad' | 'warn' | 'wait' | ''
  function erStatusLine(el, icon, text, when, action) {
    if (!el) return;
    const icons = {
      ok: ['fa-circle-check', 'var(--bs-success, #198754)'],
      bad: ['fa-circle-xmark', 'var(--bs-danger, #dc3545)'],
      warn: ['fa-triangle-exclamation', 'var(--bs-warning, #ffc107)'],
      wait: ['fa-circle-notch fa-spin', 'inherit'],
    };
    el.textContent = '';
    if (icons[icon]) {
      const i = document.createElement('i');
      i.className = 'fas fa-fw ' + icons[icon][0];
      i.style.color = icons[icon][1];
      el.appendChild(i);
      el.appendChild(document.createTextNode(' '));
    }
    el.appendChild(document.createTextNode(text));
    if (when) {
      const s = document.createElement('span');
      s.className = 'text-muted';
      s.textContent = ' (checked ' + when + ')';
      el.appendChild(s);
    }
    if (action) {
      el.appendChild(document.createTextNode(' '));
      const a = document.createElement('a');
      a.href = '#';
      a.textContent = action.text;
      a.addEventListener('click', function (e) { e.preventDefault(); action.run(); });
      el.appendChild(a);
    }
  }

  function erRenderLicenseStatus(s) {
    const el = document.getElementById('er-license-status');
    const again = { text: 'Check again', run: erCheckLicense };
    if (!s) { erStatusLine(el, '', 'Not checked with the license server yet.', '', { text: 'Check now', run: erCheckLicense }); return; }
    const when = erWhen(s.at);
    if (s.state === 'valid') { erStatusLine(el, 'ok', 'Verified with the license server.', when, again); return; }
    if (s.state === 'unreachable') {
      erStatusLine(el, 'warn', "Couldn't reach the license server. Premium keeps working while it's out of reach.", when, again);
      return;
    }
    const why = {
      not_found: "The license server doesn't recognize this key. Check it for typos, or use \"Lost your key?\" below.",
      inactive: 'This key has been turned off. Reply to your license email for help.',
      expired: 'This key has expired.',
      bound_to_other_device: 'This key is already in use on another device. Reply to your license email to move it to this one.',
    }[s.reason] || 'The license server did not accept this key.';
    erStatusLine(el, 'bad', why, when, again);
  }

  async function erCheckLicense() {
    const el = document.getElementById('er-license-status');
    erStatusLine(el, 'wait', 'Checking with the license server...');
    try {
      const res = await fetch(erUrl('license_check.php'), { method: 'POST', cache: 'no-store' });
      const j = await erReadJson(res);
      if (j && j.ok) { erRenderLicenseStatus(j.status); return; }
      erStatusLine(el, 'warn', (j && (j.error || j.message)) || 'Could not check the key.', '', { text: 'Try again', run: erCheckLicense });
    } catch (e) {
      erStatusLine(el, 'warn', 'Could not check the key (network error).', '', { text: 'Try again', run: erCheckLicense });
    }
  }

  async function erSaveKey() {
    const typed = document.getElementById('er-license-key').value.trim();
    const j = await erSave();
    if (j.status !== 'OK') return;
    if (!ER_HAS_LICENSE_KEY && typed) { location.reload(); return; } // first key: unlocks premium sections
    if (typed) erCheckLicense();
  }

  function erToggleLicenseKey() {
    const el = document.getElementById('er-license-key');
    const btn = document.getElementById('er-license-key-toggle');
    const show = el.type === 'password';
    el.type = show ? 'text' : 'password';
    btn.innerHTML = show ? '<i class="fas fa-fw fa-eye-slash"></i> Hide' : '<i class="fas fa-fw fa-eye"></i> Show';
  }

  function erRenderSiriusxmLogin(s) {
    const el = document.getElementById('er-siriusxm-login-status');
    if (!s) { erStatusLine(el, '', 'Not tested yet. Click "Connect & load channels" to test your login.'); return; }
    if (s.ok) { erStatusLine(el, 'ok', 'Signed in to SiriusXM.', erWhen(s.at)); return; }
    const why = {
      login_failed: "SiriusXM didn't accept this username and password.",
      no_login: 'Enter your SiriusXM username and password, then click Save.',
      not_installed: "SiriusXM support isn't installed on this device. See the note above.",
      no_start: "Couldn't start the SiriusXM connection. See the Encore Radio log.",
    }[s.problem] || "Couldn't sign in to SiriusXM.";
    erStatusLine(el, 'bad', why, erWhen(s.at));
  }

  // Next to the page title: is Encore Radio playing right now? Same source
  // as FPP's top-bar icon (api.php headerIndicator).
  async function erRefreshLiveStatus() {
    const el = document.getElementById('er-live-status');
    if (!el) return;
    try {
      const res = await fetch('/api/plugin/fpp-EncoreRadio/headerIndicator', { cache: 'no-store' });
      const j = await res.json();
      let text = 'Stopped', bg = 'var(--bs-secondary, #6c757d)';
      if (j && j.visible && j.icon === 'fa-circle-notch') { text = 'Connecting...'; bg = 'var(--bs-info, #0dcaf0)'; }
      else if (j && j.visible) {
        const label = (j.tooltip || '').replace(/^Encore Radio: ?/, '').replace(/^Encore Radio Playing$/, '');
        text = 'Playing' + (label ? ': ' + label : '');
        bg = 'var(--bs-success, #198754)';
      }
      el.textContent = text;
      el.title = text;
      el.style.backgroundColor = bg;
      el.style.display = '';
    } catch (e) { /* leave the last state shown */ }
  }

  (function erInitStatusLines() {
    erRenderSiriusxmLogin(ER_SXM_LOGIN);
    if (ER_HAS_LICENSE_KEY) {
      erRenderLicenseStatus(ER_LICENSE_STATUS);
      // Re-check on page load unless it was checked in the last 10 minutes.
      if (!ER_LICENSE_STATUS || Date.now() / 1000 - ER_LICENSE_STATUS.at > 600) erCheckLicense();
    }
    erRefreshLiveStatus();
    setInterval(erRefreshLiveStatus, 15000);
  })();

  function erToggleSiriusxmPassword() {
    const el = document.getElementById('er-siriusxm-password');
    if (el.value === '__unchanged__') el.value = '';
    el.type = (el.type === 'password') ? 'text' : 'password';
  }

  // SiriusXM channel picker. "Connect & load channels" dispatches the
  // "Load SiriusXM Channels" command (which logs in and caches the lineup),
  // then we populate a filterable listbox. Picking an entry fills in the
  // free-text Channel / Channel Name fields - which stay editable as a
  // fallback if the list can't load or a channel is missing.
  async function erLoadSiriusxmChannels() {
    const btn = document.getElementById('er-siriusxm-load-btn');
    const status = document.getElementById('er-siriusxm-load-status');
    const picker = document.getElementById('er-siriusxm-channel-picker');
    const filter = document.getElementById('er-siriusxm-channel-filter');
    if (btn) btn.disabled = true;
    if (status) status.textContent = 'Connecting to SiriusXM and loading channels - this can take a few seconds...';
    try {
      const res = await fetch(erUrl('sxm_load_channels.php'), { method: 'POST', cache: 'no-store' });
      const j = await erReadJson(res);
      if (!j || !j.ok) {
        if (status) status.textContent = (j && j.error) ? j.error : 'Could not load channels.';
        if (j && j.login) erRenderSiriusxmLogin(j.login);
        return;
      }
      erRenderSiriusxmLogin(j.login || { ok: true, at: Date.now() / 1000 });
      erBuildSiriusxmOptions(j.channels || []);
      if (filter) filter.style.display = '';
      if (picker) picker.style.display = '';
      if (btn) btn.innerHTML = '<i class="fas fa-fw fa-arrows-rotate"></i> Reload channel list';
      if (status) status.textContent = (j.count || (j.channels ? j.channels.length : 0)) + ' channels loaded';
    } catch (e) {
      if (status) status.textContent = 'Could not load channels (network error).';
    } finally {
      if (btn) btn.disabled = false;
    }
  }

  function erBuildSiriusxmOptions(channels) {
    const picker = document.getElementById('er-siriusxm-channel-picker');
    if (!picker) return;
    picker.innerHTML = '';
    // Group by SiriusXM genre/category (Holiday, Rock, ...) into <optgroup>s;
    // no-genre channels go under "Other", kept last. Channel-number order
    // within a group is preserved from the loader.
    const groups = {};
    const order = [];
    channels.forEach(function (c) {
      const g = ((c.genre || '').trim()) || 'Other';
      if (!groups[g]) { groups[g] = []; order.push(g); }
      groups[g].push(c);
    });
    order.sort(function (a, b) {
      if (a === 'Other') return 1;
      if (b === 'Other') return -1;
      return a.toLowerCase().localeCompare(b.toLowerCase());
    });
    order.forEach(function (g) {
      const og = document.createElement('optgroup');
      og.label = g;
      groups[g].forEach(function (c) {
        const num = (c.number !== null && c.number !== undefined) ? String(c.number) : '';
        const nm = c.name || '';
        const opt = document.createElement('option');
        opt.value = (num !== '') ? num : nm;
        opt.setAttribute('data-name', nm);
        opt.setAttribute('data-search', (num + ' ' + nm + ' ' + (c.shortName || '') + ' ' + g).toLowerCase().trim());
        opt.textContent = (num !== '' ? num + ' - ' : '') + nm + (c.unentitled ? ' (not in your plan)' : '');
        og.appendChild(opt);
      });
      picker.appendChild(og);
    });
  }

  function erFilterSiriusxmChannels() {
    const filter = document.getElementById('er-siriusxm-channel-filter');
    const picker = document.getElementById('er-siriusxm-channel-picker');
    if (!filter || !picker) return;
    const q = filter.value.toLowerCase().trim();
    // Filter options (data-search includes the genre, so typing a category
    // name matches its channels) and hide any optgroup left with nothing
    // visible. Works whether or not the list is grouped.
    const groups = picker.querySelectorAll('optgroup');
    if (groups.length) {
      Array.prototype.forEach.call(groups, function (og) {
        let anyVisible = false;
        Array.prototype.forEach.call(og.querySelectorAll('option'), function (opt) {
          const hay = opt.getAttribute('data-search') || opt.textContent.toLowerCase();
          const show = (!q || hay.indexOf(q) !== -1);
          opt.style.display = show ? '' : 'none';
          if (show) anyVisible = true;
        });
        og.style.display = anyVisible ? '' : 'none';
      });
    } else {
      Array.prototype.forEach.call(picker.options, function (opt) {
        const hay = opt.getAttribute('data-search') || opt.textContent.toLowerCase();
        opt.style.display = (!q || hay.indexOf(q) !== -1) ? '' : 'none';
      });
    }
  }

  function erPickSiriusxmChannel() {
    const picker = document.getElementById('er-siriusxm-channel-picker');
    if (!picker || picker.selectedIndex < 0) return;
    const opt = picker.options[picker.selectedIndex];
    const chEl = document.getElementById('er-siriusxm-channel');
    const nmEl = document.getElementById('er-siriusxm-channelName');
    // Fire 'input' so the unsaved-changes banner notices - picking a channel
    // is an edit the user still needs to Save.
    if (chEl) { chEl.value = opt.value; chEl.dispatchEvent(new Event('input', { bubbles: true })); }
    if (nmEl) { nmEl.value = opt.getAttribute('data-name') || ''; nmEl.dispatchEvent(new Event('input', { bubbles: true })); }
  }

  // Live now-playing line for SiriusXM. Polls a read-only endpoint that queries
  // the already-running proxy; shows nothing unless SiriusXM is actually the
  // active source. Only polls while the SiriusXM section is on screen.
  (function erSiriusxmNowPlaying() {
    const box = document.getElementById('er-siriusxm-nowplaying');
    const txt = document.getElementById('er-siriusxm-np-text');
    const section = document.getElementById('er-siriusxm-section');
    if (!box || !txt || !section) return;
    async function tick() {
      if (section.style.display === 'none') { box.style.display = 'none'; return; }
      try {
        const res = await fetch(erUrl('sxm_nowplaying.php'), { cache: 'no-store' });
        const j = await erReadJson(res);
        if (!j || !j.playing) { box.style.display = 'none'; return; }
        let label;
        if (j.isAd) {
          label = 'Commercial break';
        } else {
          const a = (j.artist || '').trim();
          const t = (j.title || '').trim();
          if (a && t) label = a + ' — ' + t;
          else if (t) label = t;
          else if (j.show) label = j.show.trim();
          else label = (j.channelName || 'On air');
        }
        txt.textContent = label;
        box.style.display = '';
      } catch (e) { /* transient - keep the last line */ }
    }
    tick();
    setInterval(tick, 15000);
  })();

  async function erSearchTuneIn() {
    const q = document.getElementById('er-tunein-search').value.trim();
    const resultsDiv = document.getElementById('er-tunein-results');
    if (!q) { resultsDiv.innerHTML = ''; return; }
    resultsDiv.innerHTML = 'Searching...';

    const res = await fetch(erUrl('search_tunein.php') + '&q=' + encodeURIComponent(q), { cache: 'no-store' });
    const j = await erReadJson(res);
    if (j.status !== 'OK' || !j.results || !j.results.length) {
      resultsDiv.innerHTML = 'No stations found.';
      return;
    }

    resultsDiv.innerHTML = '';
    j.results.forEach(function (station) {
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'er-btn';
      btn.style.display = 'block';
      btn.style.margin = '4px 0';
      btn.textContent = station.name;
      btn.onclick = function () {
        document.getElementById('er-tunein-stationId').value = station.id;
        document.getElementById('er-tunein-stationName').value = station.name;
        document.getElementById('er-tunein-streamUrl').value = station.streamUrl;
        document.getElementById('er-tunein-selected-name').textContent = station.name;
      };
      resultsDiv.appendChild(btn);
    });
  }

  // Dragging the volume slider applies it live (issue #4 - it used to
  // only take effect on the next restart) without needing a full Save:
  // debounced so a fast drag doesn't fire a request per tick, posted to
  // a narrow dedicated endpoint (not erSave()) so it can't race a
  // concurrent full Save and clobber other fields with a stale snapshot.
  // Persists too, so the dragged value survives a page reload even
  // without clicking Save.
  var erVolumeDebounceTimer = null;
  function erApplyVolumeDebounced(value) {
    clearTimeout(erVolumeDebounceTimer);
    erVolumeDebounceTimer = setTimeout(function () {
      var fd = new FormData();
      fd.append('volume', value);
      fetch(erUrl('set_volume.php'), { method: 'POST', body: fd, cache: 'no-store' }).catch(function () {});
    }, 300);
  }

  // The slider already self-saves (above), so it must not also trip the
  // form-wide "unsaved changes" banner the way every other field does
  // (erForm's own 'input'/'change' listeners, below) - that would be
  // actively misleading once the value is already persisted.
  // stopPropagation keeps this field's events from ever reaching those
  // form-level listeners in the first place, rather than calling
  // erMarkClean() afterward, which would also wrongly hide the banner for
  // any OTHER field still genuinely unsaved (the banner is one flag for
  // the whole form, not tracked per field).
  function erVolumeInput(ev) {
    document.getElementById('er-volume-label').textContent = ev.target.value;
    erApplyVolumeDebounced(ev.target.value);
    ev.stopPropagation();
  }

  async function erRemoveKey() {
    if (!confirm('Remove the license key from this device?')) return;
    const j = await erSave({ license_remove: '1' });
    if (j.status === 'OK') location.reload();
  }

  async function erSave(extra) {
    erSetStatus("Saving...");
    document.getElementById('er-rotation-json').value = JSON.stringify(erRotationEntries);
    document.getElementById('er-customstream-saved-json').value = JSON.stringify(erCustomstreamSaved);
    const form = document.getElementById('erForm');
    const fd = new FormData(form);
    Object.entries(extra || {}).forEach(function (kv) { fd.set(kv[0], kv[1]); });
    const res = await fetch(erUrl('save.php'), { method: 'POST', body: fd, cache: 'no-store' });
    const j = await erReadJson(res);
    erSetStatus(j.message || j.status || "OK");
    if (j.status === 'OK') erMarkClean();
    return j;
  }

  // Yellow "un-saved changes" banner - listens on the whole form (not each
  // field individually) so it still catches fields added later, like a new
  // Rotation entry row. Attached last, after every init-time call above
  // that sets a field's initial value/checked state, so none of that setup
  // itself is mistaken for a user edit.
  function erMarkDirty() {
    document.getElementById('er-unsaved-banner').style.display = '';
  }
  function erMarkClean() {
    document.getElementById('er-unsaved-banner').style.display = 'none';
  }
  document.getElementById('erForm').addEventListener('input', erMarkDirty);
  document.getElementById('erForm').addEventListener('change', erMarkDirty);

  // Start/Stop dispatch through FPP's own command API (see start.php/
  // stop.php) rather than exec()'ing scripts directly. That call
  // genuinely blocks until the script finishes (confirmed on real
  // hardware), so by the time it returns the outcome is already decided -
  // but the response itself carries no real detail (FPP's Command
  // protocol always reports a fixed "complete" regardless of the script's
  // actual exit code), so a quick check of api.php's headerIndicator
  // endpoint (the same one driving the top-bar icon) is what actually
  // confirms success/failure and gets a real status message.
  // wantActive=true (Start) polls up to ~40s: real-world feedback was
  // that this used to give up after just 1.6s (2 tries, 800ms apart),
  // well before a real stream has actually connected - confirmed on
  // real hardware that a perfectly healthy start (SomaFM test stream)
  // takes ~5-7s end to end just for the LOCAL pipeline (relay connect,
  // ffplay launch, volume settle), and a slower/flakier remote station
  // can easily run longer than that. Giving up at 1.6s meant erStart()
  // showed "isn't showing as active - check the log" while playback was
  // still completely normally in progress - read as a failure message
  // for something that was actually still working, which is exactly
  // the "I thought it wasn't working" report this was built to fix.
  // wantActive=false (Stop) keeps the original short window - stopping
  // is never waiting on a remote connection, so there's nothing slow to
  // poll for there.
  async function erCheckPlaybackState(wantActive) {
    const tries = wantActive ? 20 : 2;
    const intervalMs = wantActive ? 2000 : 800;
    for (let i = 0; i < tries; i++) {
      try {
        const res = await fetch('/api/plugin/fpp-EncoreRadio/headerIndicator', { cache: 'no-store' });
        const j = await res.json();
        const isActive = !!(j && j.visible);
        if (isActive === wantActive) {
          erSyncHeaderIndicator(isActive ? j : null);
          return { ok: true, indicator: j };
        }
      } catch (e) { /* retry */ }
      if (wantActive && i > 0) {
        erSetStatus("Still starting - some stations take longer to connect than others (" + (i * intervalMs / 1000) + "s so far)...");
      }
      await new Promise(function (r) { setTimeout(r, intervalMs); });
    }
    return { ok: false };
  }

  // FPP core's own top-bar icon only repaints from api/system/status's
  // "systemonly" augmentation, which defaults to a 30s poll (see
  // SetSystemAugRefreshSeconds in fpp.js) - erCheckPlaybackState above
  // already confirms the real state (within ~1.6s for Stop; up to ~40s
  // for Start, to actually cover a slow-to-connect stream rather than
  // give up early), so patch the icon immediately here instead of
  // leaving the visitor looking at a stale one (present after Stop, or
  // absent after Start) until that next poll happens to land.
  // BuildPluginHeaderIndicator is the
  // same global fpp.js uses for every plugin's icon, so this stays
  // pixel-identical to what the next real poll would render - this is
  // purely a "don't wait" optimization, not a second source of truth; that
  // next poll still runs and simply reconfirms whatever's on screen.
  function erSyncHeaderIndicator(indicator) {
    var $box = $('#header_plugin_indicators');
    if (!$box.length || typeof BuildPluginHeaderIndicator !== 'function') return;
    $box.find('[data-plugin="fpp-EncoreRadio"]').remove();
    if (indicator) {
      indicator.pluginName = 'fpp-EncoreRadio';
      $box.append(BuildPluginHeaderIndicator(indicator));
    }
  }

  async function erStart() {
    // Save first - otherwise "Start Now" plays whatever was last saved to
    // disk, not whatever's currently picked/typed on the page (e.g. a
    // playlist just selected via search/link but never explicitly saved).
    const saveResult = await erSave();
    if (saveResult.status && saveResult.status !== 'OK') {
      erSetStatus("Not started - save failed: " + (saveResult.message || saveResult.status));
      return;
    }
    erSetStatus("Starting - some sources connect in a few seconds, others take longer...");
    const res = await fetch(erUrl('start.php'), { method: 'POST', cache: 'no-store' });
    const j = await erReadJson(res);
    if (!j.ok) {
      erSetStatus("Error: " + (j.error || "could not dispatch Start"));
      return;
    }
    const result = await erCheckPlaybackState(true);
    erRefreshLiveStatus();
    if (result.ok) {
      const label = result.indicator.tooltip ? result.indicator.tooltip.replace(/^Encore Radio: /, '') : '';
      erSetStatus(label ? ("Started: " + label) : "Started.");
    } else {
      erSetStatus("Still not showing as active after 40s - the source may be slow or unreachable right now. Check plugin-fpp-EncoreRadio.log.");
    }
  }

  async function erStop() {
    erSetStatus("Stopping...");
    const res = await fetch(erUrl('stop.php'), { method: 'POST', cache: 'no-store' });
    const j = await erReadJson(res);
    if (!j.ok) {
      erSetStatus("Error: " + (j.error || "could not dispatch Stop"));
      return;
    }
    const result = await erCheckPlaybackState(false);
    erRefreshLiveStatus();
    erSetStatus(result.ok ? "Stopped." : "Dispatched - stopping may still be finishing up.");
  }

  // --- First-run guided tour -----------------------------------------
  // Same coach-mark approach as fpp-plugin-RemoteBackup's config.php:
  // steps top to bottom through this page's own sections, a spotlight +
  // arrow + popup card, auto-shown once, replayable, toggleable off.
  function erTourSelectSource(val) {
    var el = document.getElementById('er-source-' + val);
    if (el) { el.checked = true; erShowSourceSection(); }
  }

  var ER_TOUR_STEPS = [
    {
      selector: '#er-fieldset-source',
      title: 'Five Sources to Choose From',
      text: 'Two free options need nothing but what you type in here; ' +
        'TuneIn is free too. Pandora and Spotify are premium - 10 free ' +
        'trial hours, then a license key. The next few steps walk through ' +
        'each one.'
    },
    {
      selector: '#er-customstream-section',
      title: 'Internet Radio (URL) - Free',
      text: 'Any plain HTTP/HTTPS stream URL you already have - paste it ' +
        'in and give it a label. No account, no login.',
      onEnter: function () { erTourSelectSource('customstream'); }
    },
    {
      selector: '#er-netshare-section',
      title: 'Network Share - Free',
      text: 'Point at a folder on an existing SMB/CIFS share - a NAS, or a ' +
        'shared folder from a PC on the same network - and it plays every ' +
        'audio file in there, shuffled, on a loop. Nothing gets copied ' +
        'onto this device, so the library can be far bigger than local ' +
        'storage would allow.',
      onEnter: function () { erTourSelectSource('netshare'); }
    },
    {
      selector: '#er-tunein-section',
      title: 'TuneIn - Free',
      text: 'Search TuneIn\'s station directory and pick one - a real ' +
        'internet radio station, no login required.',
      onEnter: function () { erTourSelectSource('tunein'); }
    },
    {
      selector: '#er-pandora-section',
      title: 'Pandora - Premium',
      text: 'Your own Pandora account and a genre/artist station of your ' +
        'choosing. Needs your Pandora username/password and a station ID ' +
        '(the number from that station\'s URL).',
      onEnter: function () { erTourSelectSource('pandora'); }
    },
    {
      selector: '#er-spotify-section',
      title: 'Spotify - Premium',
      text: 'Your own curated playlist, not just a fixed station. Needs a ' +
        'one-time Spotify Developer App connection, then pairing this ' +
        'device once via your phone\'s Spotify app - both are explained ' +
        'right here once you pick Spotify.',
      onEnter: function () { erTourSelectSource('spotify'); }
    },
    {
      selector: '#er-fieldset-volume',
      title: 'Volume',
      text: 'Sets the level Encore Radio plays at. If you also use ' +
        'Announcement Assistant, announcements duck down from this level ' +
        'and back up automatically.'
    },
    {
      selector: '#er-fieldset-announce',
      title: 'Announcements',
      text: 'Optional. If Announcement Assistant is installed, pick one of ' +
        'its slots and a schedule (every N minutes, or specific times) to ' +
        'get radio-station-style announcements layered over the stream ' +
        'automatically - no need to add separate FPP schedule entries for it.'
    },
    {
      selector: '#er-fieldset-rotation',
      title: 'Source Rotation - Premium',
      text: 'Optional. Play a different source depending on the day and ' +
        'time instead of always the one picked above - upbeat earlier in ' +
        'the night, mellower later, something different on weekends.'
    },
    {
      selector: '#er-fieldset-fallback',
      title: 'Source Fallback - Free',
      text: 'Optional, and free. If a source fails to start, or dies partway ' +
        'through the night, Encore Radio automatically tries the next one ' +
        'in the order you set here - put a free source last as a ' +
        'guaranteed backstop, since it doesn\'t depend on an external ' +
        'account being reachable.'
    },
    {
      selector: '#er-fieldset-license',
      title: 'License (Premium)',
      text: 'Tracks your 10-hour Pandora/Spotify trial (TuneIn never counts ' +
        'against it) - the counter lives only on this device. Enter a ' +
        'license key here once you have one.'
    },
    {
      selector: '#er-save',
      title: 'Save, Start Now, Stop',
      text: 'Save your settings, or use Start Now / Stop to test right ' +
        'from here. For actual after-hours use, add two FPP Schedule ' +
        'entries calling the "Encore Radio - Start" and "Encore Radio - ' +
        'Stop" commands instead - that\'s it, you\'re done!'
    }
  ];
  var erTourIndex = -1;
  var erTourReposition = null;
  var erTourOriginalSource = '';

  function erTourBuildDom() {
    if (document.getElementById('er-tour-popup')) return;
    var hl = document.createElement('div');
    hl.id = 'er-tour-highlight';
    var arrow = document.createElement('div');
    arrow.id = 'er-tour-arrow';
    var popup = document.createElement('div');
    popup.id = 'er-tour-popup';
    popup.innerHTML =
      '<div style="padding:1rem;">' +
      '<div class="small text-muted mb-1" id="er-tour-step-of"></div>' +
      '<div class="fw-bold mb-1" id="er-tour-title"></div>' +
      '<div class="mb-2" id="er-tour-text"></div>' +
      '<div class="d-flex justify-content-between gap-2">' +
      '<button type="button" class="er-btn er-btn-secondary" id="er-tour-back">Back</button>' +
      '<button type="button" class="er-btn er-btn-secondary" id="er-tour-skip">Skip Tour</button>' +
      '<button type="button" class="er-btn" id="er-tour-next">Next</button>' +
      '</div></div>';
    document.body.appendChild(hl);
    document.body.appendChild(arrow);
    document.body.appendChild(popup);
    document.getElementById('er-tour-back').addEventListener('click', function () { erTourGo(erTourIndex - 1); });
    document.getElementById('er-tour-next').addEventListener('click', function () { erTourGo(erTourIndex + 1); });
    document.getElementById('er-tour-skip').addEventListener('click', erTourEnd);
  }

  function erTourStart() {
    var checkedSource = document.querySelector('input[name="source"]:checked');
    erTourOriginalSource = checkedSource ? checkedSource.value : '';
    erTourBuildDom();
    erTourGo(0);
  }

  function erTourGo(index) {
    if (index < 0) return;
    if (index >= ER_TOUR_STEPS.length) { erTourEnd(); return; }
    erTourIndex = index;
    var step = ER_TOUR_STEPS[index];
    if (typeof step.onEnter === 'function') step.onEnter();
    var target = document.querySelector(step.selector);
    if (!target) { erTourGo(index + 1); return; }
    document.getElementById('er-tour-step-of').textContent = 'Step ' + (index + 1) + ' of ' + ER_TOUR_STEPS.length;
    document.getElementById('er-tour-title').textContent = step.title;
    document.getElementById('er-tour-text').textContent = step.text;
    document.getElementById('er-tour-back').disabled = index === 0;
    document.getElementById('er-tour-next').textContent = (index === ER_TOUR_STEPS.length - 1) ? 'Finish' : 'Next';

    target.scrollIntoView({ behavior: 'smooth', block: 'center' });
    clearTimeout(erTourReposition);
    erTourReposition = setTimeout(erTourPosition, 260);
  }

  function erTourPosition() {
    var step = ER_TOUR_STEPS[erTourIndex];
    var target = step && document.querySelector(step.selector);
    if (!target) return;
    var rect = target.getBoundingClientRect();
    var pad = 6;
    var hl = document.getElementById('er-tour-highlight');
    hl.style.top = (rect.top - pad) + 'px';
    hl.style.left = (rect.left - pad) + 'px';
    hl.style.width = (rect.width + pad * 2) + 'px';
    hl.style.height = (rect.height + pad * 2) + 'px';

    var popup = document.getElementById('er-tour-popup');
    var arrow = document.getElementById('er-tour-arrow');
    var popupW = popup.offsetWidth || 320;
    var spaceBelow = window.innerHeight - rect.bottom;
    var below = spaceBelow >= 170 || spaceBelow >= rect.top;
    var left = Math.max(8, Math.min(rect.left, window.innerWidth - popupW - 8));
    popup.style.left = left + 'px';
    if (below) {
      popup.style.top = (rect.bottom + pad + 12) + 'px';
      popup.style.bottom = '';
    } else {
      popup.style.bottom = (window.innerHeight - rect.top + pad + 12) + 'px';
      popup.style.top = '';
    }
    var arrowLeft = Math.max(left + 14, Math.min(rect.left + rect.width / 2 - 9, left + popupW - 26));
    arrow.style.left = arrowLeft + 'px';
    arrow.className = below ? 'er-tour-arrow-above' : 'er-tour-arrow-below';
    if (below) { arrow.style.top = (rect.bottom + pad) + 'px'; arrow.style.bottom = ''; }
    else { arrow.style.bottom = (window.innerHeight - rect.top + pad) + 'px'; arrow.style.top = ''; }
  }

  function erTourEnd() {
    erTourIndex = -1;
    ['er-tour-highlight', 'er-tour-arrow', 'er-tour-popup'].forEach(function (id) {
      var el = document.getElementById(id);
      if (el) el.remove();
    });
    // The tour selects each source's radio button in turn to reveal its
    // fields while explaining them - restore whatever was actually picked
    // before the tour started so walking through it doesn't silently
    // change what Start Now/Save would use afterward.
    if (erTourOriginalSource) {
      erTourSelectSource(erTourOriginalSource);
    } else {
      document.querySelectorAll('input[name="source"]').forEach(function (el) { el.checked = false; });
      erShowSourceSection();
    }
    fetch(erUrl('mark_onboarding_seen.php'), { method: 'POST', cache: 'no-store' }).catch(function () {});
  }

  window.addEventListener('resize', function () { if (erTourIndex >= 0) erTourPosition(); });
  window.addEventListener('scroll', function () { if (erTourIndex >= 0) erTourPosition(); }, true);

  document.getElementById('er-onboarding-replay').addEventListener('click', function (e) {
    e.preventDefault();
    erTourStart();
  });

  if (!<?php echo $cfg["ui"]["onboardingSeen"] ? "true" : "false"; ?> &&
      <?php echo ($cfg["ui"]["onboardingTourEnabled"] ?? true) ? "true" : "false"; ?>) {
    erTourStart();
  }
</script>
