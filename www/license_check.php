<?php
declare(strict_types=1);
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

// POST: ask the license server whether the saved key is good, for the
// status line under the License Key box. Runs the same check Start does
// (scripts/er_premium_gate.sh), which records its answer in
// state/license_status.json. POST-only: it contacts the license server and,
// for a brand-new key, registers it to this device.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(["ok" => false, "error" => "POST required"]);
    exit;
}

require_once __DIR__ . "/er_config_lock.php";

$configFile = "/home/fpp/media/plugindata/fpp-EncoreRadio/encoreradio.json";
$statusFile = dirname(__DIR__) . "/state/license_status.json";

$cfg = [];
$state = erConfigRead($configFile, $cfg);
if ($state !== "ok") {
    echo json_encode(["ok" => false, "error" => $state === "missing" ? "No settings saved yet." : erConfigErrorMessage($state)]);
    exit;
}
$key = trim((string)($cfg["license"]["key"] ?? ""));
if ($key === "") {
    echo json_encode(["ok" => true, "status" => null]);
    exit;
}

@unlink($statusFile);
exec('bash ' . escapeshellarg(dirname(__DIR__) . "/scripts/er_premium_gate.sh") . ' check 2>/dev/null', $out, $rc);

$status = json_decode((string)@file_get_contents($statusFile), true);
if (!is_array($status) || ($status["keyTail"] ?? "") !== substr($key, -4)) {
    echo json_encode(["ok" => false, "error" => "The license check didn't finish. See the Encore Radio log."]);
    exit;
}
echo json_encode(["ok" => true, "status" => $status]);
