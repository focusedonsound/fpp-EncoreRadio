<?php
declare(strict_types=1);
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
  http_response_code(405);
  echo json_encode(["status" => "ERROR", "message" => "POST required"]);
  exit;
}

$configFile = "/home/fpp/media/plugindata/fpp-EncoreRadio/encoreradio.json";
require_once __DIR__ . "/er_config_lock.php";
$cfg = [];
erConfigRead($configFile, $cfg);
$lock = erConfigLockAuto($configFile);

$cfg = [];
$state = erConfigTryRead($configFile, $cfg);
if ($state !== "ok" && $state !== "missing") {
  echo json_encode(["status" => "ERROR", "message" => erConfigErrorMessage($state)]);
  exit;
}
$cfg["ui"]["onboardingSeen"] = true;

if (!erConfigWrite($configFile, $cfg)) {
  erConfigUnlock($lock);
  echo json_encode(["status" => "ERROR", "message" => "Failed to save"]);
  exit;
}
erConfigUnlock($lock);

echo json_encode(["status" => "OK"]);
