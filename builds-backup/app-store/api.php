<?php
// Update-check API: GET api.php?action=latest&app=amara
// Auth: WP admin session cookie (apps sign in once, then poll).
require_once __DIR__ . "/auth.php";
sv_store_require_admin(true);
header("Content-Type: application/json");
header("Cache-Control: private, no-store");
$action = $_GET["action"] ?? "latest";
$catalog = sv_store_catalog();
if ($action === "catalog") {
    echo json_encode($catalog);
    exit;
}
$appId = preg_replace("/[^a-z0-9-]/", "", strtolower($_GET["app"] ?? ""));
foreach ($catalog["apps"] ?? [] as $app) {
    if (($app["id"] ?? "") !== $appId) continue;
    $latest = $app["versions"][0] ?? null;
    if (!$latest) { echo json_encode(["app" => $appId, "status" => $app["status"] ?? "coming-soon", "latest" => null]); exit; }
    echo json_encode([
        "app" => $appId,
        "status" => "live",
        "latest_version" => $latest["version"],
        "version_code" => $latest["code"] ?? null,
        "size" => $latest["size"] ?? null,
        "sha256" => $latest["sha256"] ?? null,
        "release_date" => $latest["date"] ?? null,
        "release_notes" => $latest["notes"] ?? "",
        "download_url" => "https://skillzversity.com/store/download.php?app=" . $appId . "&version=" . $latest["version"],
    ]);
    exit;
}
http_response_code(404);
echo json_encode(["error" => "unknown_app"]);
