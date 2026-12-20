<?php
declare(strict_types=1);
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

// Search the owner's own playlists (including private ones - the global
// Search API below only ever returns public playlists) plus, when a query
// is typed, Spotify's global public-playlist catalog too - covers both
// "pick one of my own playlists" and "find some public holiday/lounge
// playlist I don't own," which is what actually makes Spotify the richer
// premium tier over TuneIn/Pandora's fixed-station model.

$configFile = "/home/fpp/media/plugindata/fpp-EncoreRadio/encoreradio.json";
$query = strtolower(trim((string)($_GET['q'] ?? '')));

function erRespond($status, $results, $message = "") {
  echo json_encode(["status" => $status, "results" => $results, "message" => $message]);
  exit;
}

$cfg = [];
if (file_exists($configFile)) {
  $j = json_decode((string)@file_get_contents($configFile), true);
  if (is_array($j)) $cfg = $j;
}
$refreshToken = trim((string)($cfg["spotify"]["refreshToken"] ?? ""));
if ($refreshToken === "") {
  erRespond("ERROR", [], "Spotify not connected yet - use the Connect button first.");
}

// Reuse the same token-refresh logic the playback scripts use, rather than
// duplicating the refresh HTTP call here.
$scriptDir = dirname(__DIR__) . "/scripts";
$token = trim((string)shell_exec("bash " . escapeshellarg("{$scriptDir}/spotify_token.sh") . " 2>/dev/null"));
if ($token === "") {
  erRespond("ERROR", [], "Could not get a valid Spotify access token - try reconnecting.");
}

function erSpotifyGet($url, $token) {
  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => ["Authorization: Bearer {$token}"],
    CURLOPT_TIMEOUT => 10,
  ]);
  $response = curl_exec($ch);
  $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);
  $data = json_decode((string)$response, true);
  return [$httpCode, is_array($data) ? $data : null];
}

[$httpCode, $data] = erSpotifyGet("https://api.spotify.com/v1/me/playlists?limit=50", $token);
if ($httpCode !== 200 || $data === null) {
  erRespond("ERROR", [], "Spotify playlist request failed (HTTP {$httpCode})");
}

$results = [];
$seenUris = [];
foreach (($data["items"] ?? []) as $pl) {
  $name = (string)($pl["name"] ?? "");
  if ($query !== "" && strpos(strtolower($name), $query) === false) continue;
  $uri = (string)($pl["uri"] ?? "");
  if ($uri === "" || isset($seenUris[$uri])) continue;
  $seenUris[$uri] = true;
  $results[] = [
    "uri" => $uri,
    "name" => $name,
    // Spotify renamed this playlist-object field from "tracks" to "items"
    // at some point after this was first written - confirmed against the
    // live API, not documented anywhere obvious.
    "trackCount" => $pl["items"]["total"] ?? ($pl["tracks"]["total"] ?? 0),
    "mine" => true,
  ];
}

// Global catalog search (public playlists only) - only worth doing once
// there's an actual query; browsing the owner's own list above already
// covers the empty-query case.
//
// limit is capped at 10 here - Spotify's playlist search silently 400s
// ("Invalid limit") above that despite most other Search API object types
// allowing up to 50, confirmed against the live API rather than assumed.
$searchMessage = "";
if ($query !== "") {
  $searchUrl = "https://api.spotify.com/v1/search?type=playlist&limit=10&q=" . urlencode($query);
  [$searchHttpCode, $searchData] = erSpotifyGet($searchUrl, $token);
  if ($searchHttpCode !== 200 || $searchData === null) {
    $searchMessage = "Catalog search failed (HTTP {$searchHttpCode}) - showing your own playlists only.";
  } else {
    foreach (($searchData["playlists"]["items"] ?? []) as $pl) {
      if (!is_array($pl)) continue; // Spotify's search results can include null entries
      $uri = (string)($pl["uri"] ?? "");
      if ($uri === "" || isset($seenUris[$uri])) continue;
      $seenUris[$uri] = true;
      $owner = (string)($pl["owner"]["display_name"] ?? "");
      $results[] = [
        "uri" => $uri,
        "name" => (string)($pl["name"] ?? "") . ($owner !== "" ? " (by {$owner})" : ""),
        "trackCount" => $pl["items"]["total"] ?? ($pl["tracks"]["total"] ?? 0),
        "mine" => false,
      ];
    }
  }
}

erRespond("OK", $results, $searchMessage);
