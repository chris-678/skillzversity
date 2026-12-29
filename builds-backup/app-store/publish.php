<?php
// the supervising assistant publish flow (CLI only, server):
// php /home/elajremo/store/publish.php <app-id> <version> <code> <apk-path> "release notes"
// Copies APK outside webroot, updates catalog, keeps latest 3 versions.
if (PHP_SAPI !== "cli") { http_response_code(403); exit("cli only\n"); }
[, $appId, $version, $code, $apk, $notes] = array_pad($argv, 6, "");
if (!$appId || !$version || !$apk || !is_file($apk)) {
    fwrite(STDERR, "usage: publish.php <app-id> <version> <code> <apk-path> \"notes\"\n"); exit(1);
}
$base = "/home/elajremo/store";
$catalogPath = "$base/catalog.json";
$catalog = json_decode((string) file_get_contents($catalogPath), true);
$dir = "$base/apks/$appId";
if (!is_dir($dir)) mkdir($dir, 0755, true);
$name = ucfirst($appId) . "-v$version.apk";
copy($apk, "$dir/$name");
$entry = ["version" => $version, "code" => (int) $code, "file" => "$appId/$name",
    "size" => filesize("$dir/$name"), "sha256" => hash_file("sha256", "$dir/$name"),
    "date" => date("Y-m-d"), "notes" => $notes];
foreach ($catalog["apps"] as &$app) {
    if ($app["id"] !== $appId) continue;
    $app["status"] = "live";
    $app["versions"] = array_values(array_filter($app["versions"] ?? [], fn($v) => $v["version"] !== $version));
    array_unshift($app["versions"], $entry);
    foreach (array_slice($app["versions"], 3) as $old) {
        $f = "$base/apks/" . $old["file"];
        if (is_file($f)) unlink($f);
    }
    $app["versions"] = array_slice($app["versions"], 0, 3);
}
file_put_contents($catalogPath, json_encode($catalog, JSON_PRETTY_PRINT));
echo "published $appId v$version ({$entry['size']} bytes) sha256 {$entry['sha256']}\n";
