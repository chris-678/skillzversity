<?php
require_once __DIR__ . "/auth.php";
sv_store_require_admin(true);
$appId = preg_replace("/[^a-z0-9-]/", "", strtolower($_GET["app"] ?? ""));
$ver = preg_replace("/[^0-9.]/", "", $_GET["version"] ?? "");
$catalog = sv_store_catalog();
$found = null;
foreach ($catalog["apps"] ?? [] as $app) {
    if (($app["id"] ?? "") !== $appId) continue;
    foreach ($app["versions"] ?? [] as $v) {
        if ($ver === "" || ($v["version"] ?? "") === $ver) { $found = $v; break 2; }
    }
}
if (!$found) { http_response_code(404); header("Content-Type: application/json"); echo json_encode(["error" => "not_found"]); exit; }
$path = "/home/elajremo/store/apks/" . $found["file"];
$real = realpath($path);
if (!$real || strpos($real, "/home/elajremo/store/apks/") !== 0 || !is_file($real)) {
    http_response_code(404); header("Content-Type: application/json"); echo json_encode(["error" => "file_missing"]); exit;
}
$size = filesize($real);
$name = basename($real);
header("Content-Type: application/vnd.android.package-archive");
header("Content-Disposition: attachment; filename=\"" . $name . "\"");
header("Accept-Ranges: bytes");
header("Cache-Control: private, no-store");
$start = 0; $end = $size - 1;
if (!empty($_SERVER["HTTP_RANGE"]) && preg_match("/bytes=(\d*)-(\d*)/", $_SERVER["HTTP_RANGE"], $m)) {
    if ($m[1] !== "") $start = (int) $m[1];
    if ($m[2] !== "") $end = min((int) $m[2], $size - 1);
    if ($start > $end) { http_response_code(416); header("Content-Range: bytes */$size"); exit; }
    http_response_code(206);
    header("Content-Range: bytes $start-$end/$size");
}
header("Content-Length: " . ($end - $start + 1));
$fh = fopen($real, "rb");
fseek($fh, $start);
$remaining = $end - $start + 1;
while ($remaining > 0 && !feof($fh)) {
    $chunk = fread($fh, min(8192, $remaining));
    if ($chunk === false || $chunk === "") break;
    echo $chunk; flush();
    $remaining -= strlen($chunk);
}
fclose($fh);
