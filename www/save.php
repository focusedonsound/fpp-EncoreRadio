<?php
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

// FPP has no login by default, so a state-changing action must never run on
// a GET - a plain <img>/<iframe> on any page an operator has open would
// otherwise be enough to trigger it. This save can wipe saved stations,
// disable Fallback, or start/stop playback, so it's POST-only.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
  http_response_code(405);
  echo json_encode(["status" => "ERROR", "message" => "POST required"]);
  exit;
}

$configFile = "/home/fpp/media/plugindata/fpp-EncoreRadio/encoreradio.json";
require_once __DIR__ . "/er_config_lock.php";

function erRespond($ok, $msg, $extra = []) {
  echo json_encode(array_merge([
    "status" => $ok ? "OK" : "ERROR",
    "message" => $msg
  ], $extra));
  exit;
}

// Same reasoning as pandora_pianobar.sh's strip_crlf() (and now
// lib_curl_secure.sh's er_curl_cfg_escape() backstop): any of these
// fields can end up spliced into a generated config file - license_key
// and spotify_clientId/clientSecret/playlistUri all eventually reach a
// curl -K config body (er_premium_gate.sh, spotify_token.sh,
// spotify_web.sh). A raw \r/\n in the value isn't just unescapable
// there, it's a real injection: curl's own config parser splits on a
// literal newline before it ever looks at quoting, so whatever follows
// becomes a brand-new curl directive (confirmed with a local test
// server: a value containing "...\noutput /some/path" made curl write
// its response to that path). Stripped here, at the source, rather
// than only relying on the bash-side backstop.
function erStripCrlf($s) {
  return str_replace(["\r", "\n"], "", $s);
}

function erDefaultConfig() {
  return [
    "source" => "",
    "relay" => ["port" => 8123],
    "volume" => 70,
    "audioNormalize" => false,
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
}

$dir = dirname($configFile);
if (!is_dir($dir)) {
  erRespond(false, "Config directory missing: $dir");
}
if (!is_writable($dir)) {
  erRespond(false, "Config directory not writable: $dir");
}

// Before the lock (a repair needs it). Never save on top of settings that
// exist but couldn't be read - that's how a license key gets wiped.
$stored = [];
$state = erConfigRead($configFile, $stored);
if ($state !== "ok" && $state !== "missing") erRespond(false, erConfigErrorMessage($state));

// Held across the whole read-merge-write below (not just the final
// rename) - this form has ~a dozen independent $_POST fields merged into
// $cfg one at a time, and any of save.php's own early erRespond() exits
// partway through that run against a concurrent writer (set_volume.php's
// live-apply, or another save.php submission) without the lock.
$lock = erConfigLockAuto($configFile);

$cfg = erDefaultConfig();
$stored = [];
$state = erConfigTryRead($configFile, $stored);
if ($state !== "ok" && $state !== "missing") erRespond(false, erConfigErrorMessage($state));
$cfg = array_replace_recursive($cfg, $stored);

// License - processed first so a freshly-pasted key can unlock premium
// fields later in this same request, not just after a reload. Key is
// the only field this form edits; trial-hour tracking lives entirely
// separately, in trial_state.json, written only by er_track_usage.sh.
// (Registration itself - the operator's email, for trial-reminder
// emails - moved out of the plugin entirely, onto the license server's
// own website; the plugin never collects or transmits it. See
// er_premium_gate.sh for the matching trial-gate logic this mirrors.)
// A blank key never erases a saved one (a page opened before the key was
// entered would otherwise wipe it on its next Save) - removing a key is its
// own explicit button.
$postedKey = erStripCrlf(trim((string)($_POST["license_key"] ?? "")));
if (($_POST["license_remove"] ?? "") === "1") {
  $cfg["license"]["key"] = "";
} elseif ($postedKey !== "") {
  $cfg["license"]["key"] = $postedKey;
}

// Pandora/Spotify/Rotation (premium) are unlocked by the free trial
// (while it has hours left) or an existing license key - never by
// anything requiring a network call or an email address. Source
// Fallback is free (auto-recovery, not a premium capability), and free
// sources (customstream/netshare/TuneIn, and Announcement scheduling)
// are never gated either. Mirrors index.php's greyed-out fields, but
// enforced here too since a disabled attribute alone doesn't stop a
// direct POST.
function erTrialSecondsRemaining() {
  $path = "/home/fpp/media/plugindata/fpp-EncoreRadio/trial_state.json";
  $used = 0;
  if (file_exists($path)) {
    $j = json_decode(@file_get_contents($path), true);
    if (is_array($j)) $used = (int)($j["trialSecondsUsed"] ?? 0);
  }
  return max(0, (10 * 3600) - $used);
}
$premiumUnlocked = erTrialSecondsRemaining() > 0 || $cfg["license"]["key"] !== "";

// Absent when no radio is picked or the picked one is greyed out - keep what
// was saved rather than clearing it.
$source = trim((string)($_POST["source"] ?? $cfg["source"]));
if (!in_array($source, ["", "customstream", "netshare", "tunein", "pandora", "siriusxm", "spotify"], true)) {
  erRespond(false, "Invalid source: $source");
}
if (in_array($source, ["pandora", "siriusxm", "spotify"], true) && !$premiumUnlocked) {
  // Keep whatever source was already configured - don't let a locked
  // source slip through even if the client-side disabled radio was
  // bypassed.
  $source = $cfg["source"];
}
$cfg["source"] = $source;

$volume = isset($_POST["volume"]) ? (int)$_POST["volume"] : $cfg["volume"];
if ($volume < 0) $volume = 0;
if ($volume > 100) $volume = 100;
$cfg["volume"] = $volume;
// Applied by scripts/er_relay.sh (ffmpeg -af dynaudnorm) on the NEXT
// relay start, same as every other source/config change here except
// volume itself (issue #4) - toggling it doesn't restart anything
// already playing.
$cfg["audioNormalize"] = isset($_POST["audioNormalize"]) && $_POST["audioNormalize"] === "1";

// Only http(s) - these values reach `ffmpeg -i` (scripts/backends/
// customstream_stream.sh), which treats its argument as a protocol
// specifier, not just a URL; ffmpeg supports plenty of other schemes
// (file:, concat:, subprocess pipes on some builds) that have no business
// being reachable from a config field.
function erIsHttpUrl($url) {
  return (bool) preg_match('#^https?://#i', $url);
}

$cfg["customstream"]["name"] = trim((string)($_POST["customstream_name"] ?? $cfg["customstream"]["name"]));
$postedStreamUrl = trim((string)($_POST["customstream_streamUrl"] ?? $cfg["customstream"]["streamUrl"]));
if ($postedStreamUrl === "" || erIsHttpUrl($postedStreamUrl)) {
  $cfg["customstream"]["streamUrl"] = $postedStreamUrl;
}

// Saved Stations (free) - a little personal library of Internet Radio URLs
// the operator can flip between without retyping. Built client-side into a
// JSON array and posted as one hidden field, same convention as Rotation's
// entries. This is deliberately independent of Rotation/Fallback (keyed
// off the five fixed source *types*, never individual URLs) -
// saving a few stations for yourself is just data entry convenience, not
// the kind of thing worth gating.
// Only touched when the field is actually present - the UI always submits
// this hidden field as part of the one full-page form, but a request that
// omits it entirely (a minimal forged POST, or a future partial-save call)
// should never silently wipe the saved list to empty.
if (isset($_POST["customstream_saved_json"])) {
  // Names double as the "Encore Radio - Play Station" command's dropdown
  // values, so they must be unique (case-insensitively, matching the
  // command's lookup) and free of double quotes (FPP's command editor
  // writes each value into a double-quoted HTML attribute). The page
  // already enforces both; a later duplicate is dropped here as a backstop.
  $customstreamSaved = [];
  $customstreamSeenNames = [];
  $customstreamSavedRaw = json_decode((string)$_POST["customstream_saved_json"], true);
  if (is_array($customstreamSavedRaw)) {
    foreach ($customstreamSavedRaw as $e) {
      if (!is_array($e)) continue;
      $url = trim((string)($e["streamUrl"] ?? ""));
      if ($url === "" || !erIsHttpUrl($url)) continue;
      $name = trim(str_replace('"', '', (string)($e["name"] ?? "")));
      $name = ($name !== "" ? $name : $url);
      $nameKey = strtolower($name);
      if (isset($customstreamSeenNames[$nameKey])) continue;
      $customstreamSeenNames[$nameKey] = true;
      $customstreamSaved[] = ["name" => $name, "streamUrl" => $url];
    }
  }
  $cfg["customstream"]["saved"] = $customstreamSaved;
}

// Reject a sharePath starting with "-": it's smbclient's first positional
// argument, and a leading dash would be parsed as an option instead of a
// share if it ever ended up first on the command line -
// scripts/backends/netshare_folder.sh already guards this too, but reject
// it here as well rather than saving a value that can only fail
// confusingly later.
$postedSharePath = trim((string)($_POST["netshare_sharePath"] ?? $cfg["netshare"]["sharePath"]));
if ($postedSharePath === "" || $postedSharePath[0] !== '-') {
  $cfg["netshare"]["sharePath"] = $postedSharePath;
}
$cfg["netshare"]["username"]  = trim((string)($_POST["netshare_username"] ?? $cfg["netshare"]["username"]));
// Only overwrite the stored password if the field was actually changed -
// same masked-field convention as pandora_password/spotify_clientSecret.
$postedSharePassword = (string)($_POST["netshare_password"] ?? "");
if ($postedSharePassword !== "" && $postedSharePassword !== "__unchanged__") {
  $cfg["netshare"]["password"] = $postedSharePassword;
}
// Reject ".." segments: netshare_folder.sh passes this as smbclient's
// initial directory (-D), and a traversal here would read/stream files
// from outside the configured folder entirely.
$postedFolder = trim((string)($_POST["netshare_folder"] ?? $cfg["netshare"]["folder"]));
if (strpos($postedFolder, '..') === false) {
  $cfg["netshare"]["folder"] = $postedFolder;
}

$cfg["tunein"]["stationId"]   = trim((string)($_POST["tunein_stationId"] ?? $cfg["tunein"]["stationId"]));
$cfg["tunein"]["stationName"] = trim((string)($_POST["tunein_stationName"] ?? $cfg["tunein"]["stationName"]));
$postedTuneinUrl = trim((string)($_POST["tunein_streamUrl"] ?? $cfg["tunein"]["streamUrl"]));
if ($postedTuneinUrl === "" || erIsHttpUrl($postedTuneinUrl)) {
  $cfg["tunein"]["streamUrl"] = $postedTuneinUrl;
}

if ($premiumUnlocked) {
  $cfg["pandora"]["username"]    = trim((string)($_POST["pandora_username"] ?? $cfg["pandora"]["username"]));
  // Only overwrite the stored password if the field was actually changed -
  // the UI sends the literal string below (see index.php) for an unmodified
  // masked field so a save never has to round-trip the real secret to the
  // browser just to redisplay it.
  $postedPassword = (string)($_POST["pandora_password"] ?? "");
  if ($postedPassword !== "" && $postedPassword !== "__unchanged__") {
    $cfg["pandora"]["password"] = $postedPassword;
  }
  $cfg["pandora"]["stationId"]   = trim((string)($_POST["pandora_stationId"] ?? $cfg["pandora"]["stationId"]));
  $cfg["pandora"]["stationName"] = trim((string)($_POST["pandora_stationName"] ?? $cfg["pandora"]["stationName"]));

  // SiriusXM (premium tier) - subscriber credentials + a channel (a plain
  // SiriusXM channel NUMBER, or a name; resolved against the live channel
  // list at play time by scripts/er_sxm_proxy.sh). Password uses the same
  // masked "__unchanged__" convention as Pandora so the real secret never
  // round-trips to the browser just to redisplay the field.
  $cfg["siriusxm"]["username"] = trim((string)($_POST["siriusxm_username"] ?? $cfg["siriusxm"]["username"]));
  $postedSxmPassword = (string)($_POST["siriusxm_password"] ?? "");
  if ($postedSxmPassword !== "" && $postedSxmPassword !== "__unchanged__") {
    $cfg["siriusxm"]["password"] = $postedSxmPassword;
  }
  $cfg["siriusxm"]["channel"]     = trim((string)($_POST["siriusxm_channel"] ?? $cfg["siriusxm"]["channel"]));
  // channelName is just a friendly label for the header indicator / status;
  // defaults to the channel the operator typed when left blank.
  $postedSxmName = trim((string)($_POST["siriusxm_channelName"] ?? $cfg["siriusxm"]["channelName"]));
  $cfg["siriusxm"]["channelName"] = $postedSxmName !== "" ? $postedSxmName : $cfg["siriusxm"]["channel"];
  // Proxy port: loopback only, digits, kept clear of the relay's own 8123.
  $postedSxmPort = (int)($_POST["siriusxm_proxyPort"] ?? $cfg["siriusxm"]["proxyPort"]);
  if ($postedSxmPort >= 1024 && $postedSxmPort <= 65535 && $postedSxmPort !== 8123) {
    $cfg["siriusxm"]["proxyPort"] = $postedSxmPort;
  }
  $postedSxmBitrate = trim((string)($_POST["siriusxm_bitrate"] ?? $cfg["siriusxm"]["bitrate"]));
  if (in_array($postedSxmBitrate, ["32k", "64k", "96k", "128k", "256k"], true)) {
    $cfg["siriusxm"]["bitrate"] = $postedSxmBitrate;
  }
  // Anti-idle keepalive: periodically re-tune SiriusXM so its server-side
  // ~4h "Are you still there?" gate never trips during unattended overnight
  // playback (see scripts/er_sxm_keepalive.sh). On by default. The interval
  // is clamped to a sane range here AND in the watchdog; kept under the ~4h
  // cutoff it exists to stay below.
  if (!isset($cfg["siriusxm"]["keepalive"]) || !is_array($cfg["siriusxm"]["keepalive"])) {
    $cfg["siriusxm"]["keepalive"] = ["enabled" => true, "intervalMinutes" => 180];
  }
  $cfg["siriusxm"]["keepalive"]["enabled"] = isset($_POST["siriusxm_keepalive_enabled"]);
  $postedSxmKaMins = (int)($_POST["siriusxm_keepalive_intervalMinutes"] ?? $cfg["siriusxm"]["keepalive"]["intervalMinutes"]);
  $cfg["siriusxm"]["keepalive"]["intervalMinutes"] = max(15, min(230, $postedSxmKaMins));

  // Spotify (premium tier) - only the form-editable fields; accessToken/
  // refreshToken/tokenExpiresAt come from the OAuth callback, deviceName
  // from the installer, and array_replace_recursive above already preserved
  // all of those, so only overwrite the subset this form actually edits.
  $cfg["spotify"]["clientId"] = erStripCrlf(trim((string)($_POST["spotify_clientId"] ?? $cfg["spotify"]["clientId"])));
  $postedSecret = erStripCrlf(trim((string)($_POST["spotify_clientSecret"] ?? "")));
  if ($postedSecret !== "" && $postedSecret !== "__unchanged__") {
    $cfg["spotify"]["clientSecret"] = $postedSecret;
  }
  $cfg["spotify"]["playlistUri"] = erStripCrlf(trim((string)($_POST["spotify_playlistUri"] ?? $cfg["spotify"]["playlistUri"])));
  $cfg["spotify"]["playlistName"] = trim((string)($_POST["spotify_playlistName"] ?? $cfg["spotify"]["playlistName"]));
}
// else: leave $cfg["pandora"]/$cfg["spotify"] exactly as loaded - trial
// exhausted and no license key, so none of this is accepted yet.

$validSources = ["customstream", "netshare", "tunein", "pandora", "siriusxm", "spotify"];

if ($premiumUnlocked) {
  // Rotation (premium) - entries are built client-side into a JSON array
  // (day checkboxes + start/end time + source per row don't map cleanly
  // onto plain form fields) and posted as one hidden field.
  $cfg["rotation"]["enabled"] = isset($_POST["rotation_enabled"]) && $_POST["rotation_enabled"] === "1";
  $validDays = ["mon", "tue", "wed", "thu", "fri", "sat", "sun"];
  if (isset($_POST["rotation_entries_json"])) {
    $rotationEntries = [];
    $rotationRaw = json_decode((string)$_POST["rotation_entries_json"], true);
    if (is_array($rotationRaw)) {
      foreach ($rotationRaw as $e) {
        if (!is_array($e)) continue;
        $source = (string)($e["source"] ?? "");
        $start = (string)($e["startTime"] ?? "");
        $end = (string)($e["endTime"] ?? "");
        $days = array_values(array_intersect((array)($e["days"] ?? []), $validDays));
        if (!in_array($source, $validSources, true)) continue;
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $start)) continue;
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $end)) continue;
        if (empty($days)) continue;
        $rotationEntries[] = ["days" => $days, "startTime" => $start, "endTime" => $end, "source" => $source];
      }
    }
    $cfg["rotation"]["entries"] = $rotationEntries;
  }
}
// else: leave $cfg["rotation"] exactly as loaded - Rotation is premium.

// Fallback is free - auto-recovery if a source dies, not a premium
// capability - so it's never gated, unlike Rotation just above. Five
// ordered priority dropdowns rather than a drag-and-drop list, simplest
// reliable UI for a handful of fixed options.
$cfg["fallback"]["enabled"] = isset($_POST["fallback_enabled"]) && $_POST["fallback_enabled"] === "1";
// Gated on the first dropdown's presence, not the checkbox - all 5 are
// always rendered together, so this tells a genuine full-form submission
// apart from a request that just omits this section (which should leave
// the existing chain alone, not silently clear it to empty).
if (isset($_POST["fallback_priority_1"])) {
  $fallbackChain = [];
  for ($i = 1; $i <= 5; $i++) {
    $pick = trim((string)($_POST["fallback_priority_{$i}"] ?? ""));
    if ($pick === "" || !in_array($pick, $validSources, true)) continue;
    if (in_array($pick, $fallbackChain, true)) continue; // no duplicates
    $fallbackChain[] = $pick;
  }
  $cfg["fallback"]["chain"] = $fallbackChain;
}

// Announcement Assistant scheduling (M2)
$cfg["announce"]["enabled"] = isset($_POST["announce_enabled"]) && $_POST["announce_enabled"] === "1";
// slot is an AA slot index (see loadAASlots() in index.php) - digits only.
// It ends up in a JSON body er_announce_scheduler.sh POSTs to FPP's own
// /api/command as root; that call is now built with jq --arg rather than
// string interpolation regardless, but there's no reason to accept or
// store anything other than a plain index here either.
$postedSlot = trim((string)($_POST["announce_slot"] ?? $cfg["announce"]["slot"]));
if ($postedSlot === "" || ctype_digit($postedSlot)) {
  $cfg["announce"]["slot"] = $postedSlot;
}

$mode = trim((string)($_POST["announce_mode"] ?? $cfg["announce"]["mode"]));
if (!in_array($mode, ["cadence", "times"], true)) $mode = "cadence";
$cfg["announce"]["mode"] = $mode;

$cadence = isset($_POST["announce_cadenceMinutes"]) ? (int)$_POST["announce_cadenceMinutes"] : $cfg["announce"]["cadenceMinutes"];
if ($cadence < 1) $cadence = 1;
$cfg["announce"]["cadenceMinutes"] = $cadence;

// Times come from a textarea, one HH:MM per line (or comma-separated) -
// simplest input the owner can type freely rather than a multi-row picker.
if (isset($_POST["announce_times"])) {
  $timesRaw = (string)$_POST["announce_times"];
  $times = [];
  foreach (preg_split('/[\s,]+/', $timesRaw) as $t) {
    $t = trim($t);
    if ($t !== "" && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t)) {
      $times[] = $t;
    }
  }
  $cfg["announce"]["times"] = array_values(array_unique($times));
}

if (!erConfigWrite($configFile, $cfg)) {
  erConfigUnlock($lock);
  erRespond(false, "Failed to write config file: $configFile");
}
// Released explicitly here rather than left to the shutdown-function
// backstop - the Spotify-sync dispatch just below is a network call
// (loopback, but still a round trip) and must not hold the config lock
// across it.
erConfigUnlock($lock);

// Fire-and-forget: only Raspotify's enabled/running state depends on this
// (see scripts/er_sync_spotify_service.sh for why it can't just be set
// unconditionally at install) - a dispatch failure here just means it's
// re-synced on the next save, so it must never fail the save itself.
$ch = curl_init('http://localhost/api/command/' . rawurlencode('Encore Radio - Sync Spotify Service'));
curl_setopt_array($ch, [
  CURLOPT_RETURNTRANSFER => true,
  CURLOPT_POST => true,
  CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
  CURLOPT_POSTFIELDS => '[]',
  CURLOPT_TIMEOUT => 15,
]);
@curl_exec($ch);
curl_close($ch);

// Apply the saved volume live if something's currently playing (issue #4
// - it used to only take effect on the next restart). Same backgrounded
// call as www/set_volume.php's own live-apply; see er_apply_volume.sh.
$scriptsDir = dirname(__DIR__) . '/scripts';
exec('nohup bash ' . escapeshellarg("{$scriptsDir}/er_apply_volume.sh") . ' ' . escapeshellarg((string)$volume)
    . ' > /dev/null 2>&1 &');

erRespond(true, "Saved.");
