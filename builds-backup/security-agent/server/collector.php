<?php
// Aegis collector: system-cron scans (not WP-Cron). Quick every 15 min,
// full hourly. Silent when clean: incidents/feed only on findings, deduped.
// Usage: php collector.php [quick|full|baseline|scan]
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once '/home/elajremo/security-agent/lib/aegis-lib.php';

$mode = $argv[1] ?? 'quick';
$cfg = aegis_config();
if (($cfg['mode'] ?? 'active') === 'off' || empty($cfg['features']['collector'])) {
    echo json_encode(['skipped' => 'collector disabled']) . "\n"; exit;
}
$home = '/home/elajremo';
$docroot = $home . '/www.skillzversity.com';
$summary = ['mode' => $mode, 'started' => aegis_iso(), 'findings' => []];

function aegis_sh(string $cmd, int $timeout = 60): string {
    $out = shell_exec('timeout ' . $timeout . ' env PATH=/usr/local/bin:/bin:/usr/bin WP_CLI_PHP=/usr/local/bin/php bash -c ' . escapeshellarg($cmd) . ' 2>/dev/null');
    return is_string($out) ? trim($out) : '';
}
function aegis_wp(string $path, string $args, int $timeout = 60): string {
    return aegis_sh('/usr/local/bin/wp --path=' . escapeshellarg($path) . ' ' . $args, $timeout);
}

/* ---------- File integrity baseline + diff + uploads script scan ---------- */
function aegis_integrity_targets(string $home, string $docroot): array {
    // All custom code: mu-plugins, every sv-* plugin, the LMS, the custom
    // theme, standalone agent apps, config. Third-party wordpress.org
    // plugins are covered by known-good checksums instead of baseline,
    // so their updates do not create false drift.
    $targets = [$docroot . '/wp-content/mu-plugins'];
    foreach (glob($docroot . '/wp-content/plugins/sv-*', GLOB_ONLYDIR) ?: [] as $d) $targets[] = $d;
    foreach (['skillzversity-lms', 'divisero-multicurrency-for-woocommerce'] as $slug) {
        $targets[] = $docroot . '/wp-content/plugins/' . $slug;
    }
    foreach (glob($docroot . '/wp-content/themes/*', GLOB_ONLYDIR) ?: [] as $d) $targets[] = $d;
    foreach (['agents', 'eden', 'store', 'mail-app', 'studio', 'security'] as $app) {
        $targets[] = $docroot . '/' . $app;
    }
    $targets[] = $docroot . '/wp-config.php';
    $targets[] = $docroot . '/.htaccess';
    return $targets;
}
function aegis_hash_tree(array $targets, int $maxFiles = 20000): array {
    $out = [];
    foreach ($targets as $t) {
        if (is_file($t)) { $out[$t] = hash_file('sha256', $t); continue; }
        if (!is_dir($t)) continue;
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($t, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (!$f->isFile()) continue;
            if (!preg_match('/\.(php|js|css|htaccess)$/i', $f->getFilename())
                && $f->getFilename() !== '.htaccess') continue;
            if ($f->getSize() > 5 * 1024 * 1024) continue;
            $out[$f->getPathname()] = hash_file('sha256', $f->getPathname());
            if (count($out) >= $maxFiles) break 2;
        }
    }
    return $out;
}
function aegis_scan_uploads(string $docroot, array $cfg): array {
    $uploads = $docroot . '/wp-content/uploads';
    $found = [];
    if (!is_dir($uploads)) return $found;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($uploads, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (!$f->isFile()) continue;
        if (aegis_upload_script_check($f->getFilename()) === null) continue;
        if (str_contains($f->getPathname(), '/sv-backups/')) continue; // known backup dir, handled separately
        // Protective placeholders are not threats: empty files, silence-is-golden
        // index.php/index.html, and .htaccess without a PHP handler directive.
        if ($f->getSize() === 0) continue;
        $base = strtolower($f->getFilename());
        $content = $f->getSize() < 65536 ? (string) file_get_contents($f->getPathname()) : '';
        if (in_array($base, ['index.php', 'index.html', 'index.htm'], true)
            && !preg_match('/\$_(GET|POST|REQUEST|FILES|COOKIE)|eval\s*\(|shell_exec|passthru|base64_decode\s*\(/i', $content)) continue;
        if ($base === '.htaccess'
            && !preg_match('/AddHandler|SetHandler|php_value|auto_prepend/i', $content)) continue;
        $found[] = $f->getPathname();
        if (count($found) >= 50) break;
    }
    foreach ($found as $path) {
        $quarantined = null;
        if (!empty($cfg['auto_quarantine_upload_php']) && ($cfg['mode'] ?? 'active') === 'active') {
            aegis_ensure_state();
            $dest = aegis_state_dir() . '/quarantine/' . date('Ymd-His') . '-' . basename($path)
                  . '.' . substr(hash('sha256', $path), 0, 8) . '.quarantined';
            if (@rename($path, $dest)) {
                $quarantined = $dest;
                aegis_write_json('quarantine-map.json', array_merge(
                    (array) aegis_read_json('quarantine-map.json', []),
                    [$dest => ['original' => $path, 'ts' => aegis_iso(),
                                'hash' => hash_file('sha256', $dest)]]));
                aegis_approval_create('restore_file', ['quarantined' => $dest, 'original' => $path],
                    'Restore quarantined upload script if it is legitimate.', 'high');
            }
        }
        aegis_incident('critical', 'upload_php_found', 'Executable file found in uploads',
            $path . ($quarantined ? ' was auto-quarantined outside the webroot (reversible in approvals).'
                                   : ' could not be auto-quarantined; review now.'),
            'upload-php:' . hash('sha256', $path), ['path' => $path, 'quarantined' => $quarantined]);
    }
    return $found;
}

$current = aegis_hash_tree(aegis_integrity_targets($home, $docroot));
if ($mode === 'baseline') {
    aegis_write_json('baseline.json', ['created' => aegis_iso(), 'files' => $current]);
    // also bless current self-integrity hashes, hashed directly from the
    // deployed files (pending values can be stale right after a deploy)
    $si = aegis_read_json('self-integrity.json', []);
    $muFile = $docroot . '/wp-content/mu-plugins/sv-aegis.php';
    $libFile = '/home/elajremo/security-agent/lib/aegis-lib.php';
    if (is_file($muFile)) $si['mu_hash'] = hash_file('sha256', $muFile);
    if (is_file($libFile)) $si['lib_hash'] = hash_file('sha256', $libFile);
    $si['pending_mu_hash'] = $si['mu_hash'] ?? null;
    $si['pending_lib_hash'] = $si['lib_hash'] ?? null;
    $si['checked_ts'] = time();
    aegis_write_json('self-integrity.json', $si);
    aegis_audit('baseline.created', ['files' => count($current)]);
    $summary['baseline_files'] = count($current);
} else {
    $baseline = aegis_read_json('baseline.json', null);
    if (!is_array($baseline) || empty($baseline['files'])) {
        aegis_write_json('baseline.json', ['created' => aegis_iso(), 'files' => $current]);
        $summary['baseline_created'] = count($current);
    } else {
        $old = $baseline['files'];
        $changed = []; $added = []; $removed = [];
        foreach ($current as $p => $h) {
            if (!isset($old[$p])) $added[] = $p;
            elseif (!hash_equals((string) $old[$p], (string) $h)) $changed[] = $p;
        }
        foreach ($old as $p => $h) if (!isset($current[$p])) $removed[] = $p;
        $summary['integrity'] = ['changed' => count($changed), 'added' => count($added),
                                 'removed' => count($removed)];
        if ($changed || $added || $removed) {
            $fp = 'integrity:' . hash('sha256', json_encode([$changed, $added, $removed]));
            aegis_incident('high', 'file_integrity', 'Custom code files changed',
                'Changed: ' . implode(', ', array_slice($changed, 0, 8))
                . ' Added: ' . implode(', ', array_slice($added, 0, 8))
                . ' Removed: ' . implode(', ', array_slice($removed, 0, 8))
                . '. If this was a planned deploy, accept the new baseline in approvals.',
                $fp, ['changed' => array_slice($changed, 0, 30), 'added' => array_slice($added, 0, 30),
                      'removed' => array_slice($removed, 0, 30)]);
            aegis_approval_create('accept_baseline', ['fingerprint' => $fp],
                'Accept current custom-code hashes as the new integrity baseline (planned deploy).', 'medium');
            $summary['findings'][] = 'file_integrity';
        }
    }
}
$summary['upload_scripts_found'] = count(aegis_scan_uploads($docroot, $cfg));

/* ---------- Backup exposure + recency + failing backup crons ---------- */
$backupDirs = [
    $docroot . '/wp-content/updraft' => 'UpdraftPlus backups inside webroot',
    $docroot . '/wp-content/uploads/sv-backups' => 'SV backups inside uploads (webroot)',
];
$backupReport = [];
foreach ($backupDirs as $dir => $label) {
    $st = aegis_dir_stats($dir);
    $backupReport[$dir] = $st + ['label' => $label];
    if ($st['exists'] && $st['bytes'] > 1048576) { // ignore deny placeholders left after a move
        $ageDays = $st['newest_ts'] ? round((time() - $st['newest_ts']) / 86400, 1) : null;
        aegis_incident('high', 'backup_in_webroot', $label,
            round($st['bytes'] / 1073741824, 2) . ' GB, ' . $st['files'] . ' files, newest '
            . ($st['newest'] ?? 'unknown') . ' (' . $ageDays . ' days old). Backups in the webroot '
            . 'are one server misconfiguration away from download. Move outside webroot is queued '
            . 'for approval; nothing is deleted.',
            'backup-webroot:' . $dir . ':' . date('Y-W'), ['dir' => $dir, 'bytes' => $st['bytes']]);
        aegis_approval_create('move_backups_outside_webroot', ['dir' => $dir],
            'Move ' . $label . ' outside the webroot (rename, reversible, no deletion).', 'medium');
        $summary['findings'][] = 'backup_in_webroot';
    }
}
foreach ([$home . '/hopebay-backups/backup.log', $home . '/wccrm-unified/backups/backup.log'] as $log) {
    if (!is_readable($log)) continue;
    $tail = aegis_sh('tail -n 3 ' . escapeshellarg($log));
    $mtime = filemtime($log);
    // Only the latest run counts: old error lines above a fresh success
    // must not keep re-alerting (fixed 2026-12-30).
    $lastOk = (bool) preg_match('/Backup written/i', $tail);
    if ((!$lastOk && preg_match('/error|fail|denied|no such/i', $tail)) || time() - $mtime > 3 * 86400) {
        aegis_incident('medium', 'backup_cron', 'Backup cron may be failing: ' . basename(dirname($log)),
            'Log last written ' . aegis_iso($mtime) . '. Recent lines suggest failure or staleness. '
            . 'Check the off-server copy in Muse workspace security-agent/offserver-backups.',
            'backup-cron:' . $log . ':' . date('Y-W'), ['log' => $log]);
        $summary['findings'][] = 'backup_cron';
    }
}

/* ---------- Server + email posture ---------- */
$posture = ['checked' => aegis_iso()];
$df = aegis_sh("df -P /home | tail -1 | awk '{print $5}'");
$posture['disk_used_percent'] = (int) trim($df, '%');
if ($posture['disk_used_percent'] >= 85) {
    aegis_incident('high', 'disk', 'Disk ' . $posture['disk_used_percent'] . '% full',
        'Server disk is filling. Backups in the webroot are a major share.', 'disk:' . date('Y-m-d'), []);
    $summary['findings'][] = 'disk';
}
// SSL expiry
$ctx = stream_context_create(['ssl' => ['capture_peer_cert' => true, 'verify_peer' => false]]);
$sock = @stream_socket_client('ssl://skillzversity.com:443', $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $ctx);
if ($sock) {
    $params = stream_context_get_params($sock);
    $cert = openssl_x509_parse($params['options']['ssl']['peer_certificate']);
    fclose($sock);
    $posture['ssl_expires'] = aegis_iso((int) ($cert['validTo_time_t'] ?? 0));
    $posture['ssl_days_left'] = (int) floor(((int) ($cert['validTo_time_t'] ?? 0) - time()) / 86400);
    if ($posture['ssl_days_left'] < 21) {
        aegis_incident('high', 'ssl_expiry', 'SSL expires in ' . $posture['ssl_days_left'] . ' days',
            'skillzversity.com certificate expires ' . $posture['ssl_expires'] . '.', 'ssl:' . date('Y-m'), []);
        $summary['findings'][] = 'ssl';
    }
}
// DNS email posture
$txt = dns_get_record('skillzversity.com', DNS_TXT) ?: [];
$spf = null;
foreach ($txt as $r) if (str_starts_with($r['txt'] ?? '', 'v=spf1')) $spf = $r['txt'];
$dmarcRec = dns_get_record('_dmarc.skillzversity.com', DNS_TXT) ?: [];
$dmarc = $dmarcRec[0]['txt'] ?? null;
$dkim = null;
foreach (['default', 'google', 'selector1', 'selector2', 'mail'] as $sel) {
    $r = dns_get_record($sel . '._domainkey.skillzversity.com', DNS_TXT) ?: [];
    if ($r) { $dkim = $sel; break; }
}
$posture['spf'] = $spf; $posture['dmarc'] = $dmarc; $posture['dkim_selector'] = $dkim;
if ($dmarc && str_contains($dmarc, 'p=none')) {
    aegis_incident('medium', 'dmarc_none', 'DMARC is monitor-only (p=none)',
        'Spoofed mail claiming to be Skillzversity is not rejected by receivers. '
        . 'Tightening to quarantine/reject needs Chris approval after report review.',
        'dmarc-none:' . date('Y-m'), []);
    $summary['findings'][] = 'dmarc';
}
if ($spf && str_contains($spf, '~all')) {
    $posture['spf_softfail'] = true;
}
// Readable server signals (honest gaps when root-only)
$posture['csf_deny_readable'] = is_readable('/etc/csf/csf.deny');
$posture['csf_deny_count'] = $posture['csf_deny_readable']
    ? count(file('/etc/csf/csf.deny') ?: []) : null;
$posture['lfd_log_readable'] = is_readable('/var/log/lfd.log');
$posture['ssh_log_readable'] = is_readable('/var/log/secure');
$posture['mail_queue'] = is_numeric($q = aegis_sh('exim -bpc', 15)) ? (int) $q : null;
if ($posture['csf_deny_count'] !== null && $posture['csf_deny_count'] >= 190) {
    aegis_incident('medium', 'csf_deny_saturated', 'CSF deny list near cap',
        $posture['csf_deny_count'] . ' entries. Oldest blocks roll off, so repeat attackers return.',
        'csf-deny:' . date('Y-W'), []);
    $summary['findings'][] = 'csf';
}
// Wordfence + account posture via WP-CLI (read-only)
$prefix = aegis_wp($docroot, 'db prefix', 30) ?: 'wp_';
$wf = aegis_wp($docroot, "db query \"SELECT name,val FROM {$prefix}wfconfig WHERE name IN ('wafStatus','learningModeGracePeriodEnabled')\" --skip-column-names", 30);
$posture['wordfence_config_raw'] = $wf !== '' ? $wf : 'unreadable';
$posture['admin_count'] = (int) aegis_wp($docroot, 'user list --role=administrator --format=count', 30);
$posture['user_count'] = (int) aegis_wp($docroot, 'user list --format=count', 60);
$posture['registration_open'] = aegis_wp($docroot, 'option get users_can_register', 30) === '1';
aegis_write_json('posture.json', $posture);
$summary['posture'] = $posture;

/* ---------- cPanel / digest mail relevance filter (headers only) ---------- */
if (!empty($cfg['features']['mail_digest_watch'])) {
    $seen = (array) aegis_read_json('digest-seen.json', []);
    $newSeen = $seen;
    foreach (['new', 'cur'] as $box) {
        $dir = $home . '/mail/skillzversity.com/postmaster/' . $box;
        if (!is_dir($dir)) continue;
        foreach (scandir($dir) ?: [] as $f) {
            $p = $dir . '/' . $f;
            if (!is_file($p) || time() - filemtime($p) > 7 * 86400) continue;
            $id = hash('sha256', $f);
            if (isset($seen[$id])) continue;
            $newSeen[$id] = time();
            $head = (string) file_get_contents($p, false, null, 0, 4096);
            if (!preg_match('/^Subject:\s*(.+)$/mi', $head, $m)) continue;
            $subject = trim($m[1]);
            if (preg_match('/dmarc|aggregate report|report domain/i', $subject)) continue; // routine DMARC noise
            if (!preg_match('/cpanel|wordpress|update|security|ssl|disk|backup|exim|csf|lfd/i', $subject)) continue;
            $actionable = (bool) preg_match('/fail|error|expir|critical|action required|quota|full/i', $subject);
            $updateNotice = (bool) preg_match('/update.*available|new version|upgrade/i', $subject);
            if (!$actionable && !$updateNotice) continue; // relevance: action/result/critical only
            aegis_incident($actionable ? 'medium' : 'low', 'mail_digest',
                'Server digest: ' . substr($subject, 0, 120),
                'Relevance-filtered from postmaster mail (subject only, body not read). '
                . ($actionable ? 'Looks actionable.' : 'Informational.'),
                'digest:' . hash('sha256', $subject), []);
            $summary['findings'][] = 'mail_digest';
        }
    }
    // prune seen older than 30 days
    $newSeen = array_filter($newSeen, fn($t) => time() - (int) $t < 30 * 86400);
    aegis_write_json('digest-seen.json', $newSeen);
}

/* ---------- Full mode: multi-site inventory + update triage ---------- */
if ($mode === 'full') {
    $sites = [
        ['label' => 'Skillzversity', 'path' => $docroot],
        ['label' => 'Elajuase', 'path' => $home . '/public_html'],
        ['label' => 'Strip of Gaza', 'path' => $home . '/stripofgaza.ca'],
        ['label' => 'QA staging', 'path' => $home . '/public_html/qa.skillzversity.com'],
        ['label' => 'Heroes demo (static app, no WP)', 'path' => $home . '/public_html/demo.skillzversity.com'],
        ['label' => 'WCCRM (standalone app, no WP)', 'path' => $home . '/public_html/wccrm.skillzversity.com'],
        ['label' => 'EMN (static, no WP)', 'path' => $home . '/evangelismmobilizationnetwork.org'],
        ['label' => 'izuchukwu.ca (static, no WP)', 'path' => $home . '/izuchukwu-ca'],
    ];
    $inventory = ['checked' => aegis_iso(), 'sites' => []];
    $changelogCache = (array) aegis_read_json('changelog-cache.json', []);
    foreach ($sites as $site) {
        $path = $site['path'];
        if (!is_file($path . '/wp-config.php')) {
            $inventory['sites'][] = $site + ['wordpress' => false,
                'note' => 'No wp-config.php; standalone/static, covered by file-integrity where listed.'];
            continue;
        }
        $core = aegis_wp($path, 'core version', 30);
        $coreUpdate = aegis_wp($path, 'core check-update --format=json', 60);
        $pluginsJson = aegis_wp($path, 'plugin list --fields=name,status,version,update,update_version --format=json', 90);
        $themesJson = aegis_wp($path, 'theme list --fields=name,status,version,update,update_version --format=json', 60);
        $plugins = json_decode($pluginsJson, true) ?: [];
        $themes = json_decode($themesJson, true) ?: [];
        $updates = [];
        foreach (array_merge($plugins, $themes) as $item) {
            if (($item['update'] ?? '') !== 'available') continue;
            $slug = (string) $item['name'];
            $changelog = '';
            $cacheKey = $slug . '@' . ($item['update_version'] ?? '');
            if (isset($changelogCache[$cacheKey]) && time() - (int) $changelogCache[$cacheKey]['ts'] < 86400) {
                $changelog = (string) $changelogCache[$cacheKey]['text'];
            } else {
                $url = 'https://api.wordpress.org/plugins/info/1.2/?action=plugin_information'
                     . '&request%5Bslug%5D=' . urlencode($slug);
                $ch = curl_init($url);
                curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15,
                    CURLOPT_USERAGENT => 'Skillzversity-Aegis/1.0']);
                $resp = curl_exec($ch);
                curl_close($ch);
                $info = $resp ? json_decode($resp, true) : null;
                if (is_array($info) && !empty($info['sections']['changelog'])) {
                    $changelog = substr(trim(strip_tags((string) $info['sections']['changelog'])), 0, 2000);
                }
                $changelogCache[$cacheKey] = ['ts' => time(), 'text' => $changelog];
            }
            $sev = aegis_changelog_severity($changelog);
            $isWoo = $slug === 'woocommerce';
            $updates[] = ['slug' => $slug, 'from' => $item['version'] ?? '',
                          'to' => $item['update_version'] ?? '', 'severity' => $sev,
                          'changelog_excerpt' => substr($changelog, 0, 500),
                          'handled_separately' => $isWoo];
            aegis_approval_create('update_plugin',
                ['site' => $site['label'], 'path' => $path, 'slug' => $slug,
                 'from' => $item['version'] ?? '', 'to' => $item['update_version'] ?? '',
                 'handled_separately' => $isWoo],
                $site['label'] . ': update ' . $slug . ' ' . ($item['version'] ?? '') . ' to '
                . ($item['update_version'] ?? '') . '. Severity ' . $sev['severity'] . ' ('
                . $sev['label'] . '). Snapshot taken before update, rollback kept.'
                . ($isWoo ? ' WooCommerce is handled in a separate parallel task; Aegis will not execute this one.' : ''),
                $sev['severity'] === 'high' ? 'high' : 'medium');
            if ($sev['severity'] === 'high') {
                aegis_incident('high', 'security_update', 'Security update available: ' . $slug,
                    $site['label'] . ' ' . $slug . ' ' . ($item['version'] ?? '') . ' to '
                    . ($item['update_version'] ?? '') . '. ' . $sev['label'] . '. Queued for approval.',
                    'sec-update:' . $site['label'] . ':' . $slug . ':' . ($item['update_version'] ?? ''), []);
                $summary['findings'][] = 'security_update';
            }
        }
        $coreUpdates = json_decode($coreUpdate, true);
        if (is_array($coreUpdates) && $coreUpdates) {
            aegis_approval_create('update_core', ['site' => $site['label'], 'path' => $path,
                'from' => $core, 'to' => $coreUpdates[0]['version'] ?? ''],
                $site['label'] . ': WordPress core update available. Snapshot and rollback plan required.',
                'high');
        }
        $inventory['sites'][] = $site + ['wordpress' => true, 'core' => $core,
            'plugins' => $plugins, 'themes' => $themes, 'updates' => $updates,
            'core_updates' => is_array($coreUpdates) ? $coreUpdates : []];
    }
    aegis_write_json('changelog-cache.json', $changelogCache);
    aegis_write_json('inventory.json', $inventory);
    $summary['inventory_sites'] = count($inventory['sites']);
    $summary['updates_queued'] = count(array_filter(aegis_approvals(),
        fn($a) => ($a['status'] ?? '') === 'pending' && str_starts_with($a['type'] ?? '', 'update_')));
}


/* ---------- Known-good checksum + malware heuristic scan ---------- */
/**
 * Wordfence-equivalent file scanning, honestly scoped: WordPress core
 * checksums from api.wordpress.org, plugin checksums from
 * downloads.wordpress.org/plugin-checksums where the plugin is on
 * wordpress.org, custom code (sv-*, LMS, theme, standalone apps) via the
 * integrity baseline, plus PHP malware heuristics. Anything that cannot
 * be verified is labelled unverified, never assumed clean.
 */
function aegis_fetch_json_cached(string $url, int $ttl = 86400): ?array {
    $cache = (array) aegis_read_json('checksums-cache.json', []);
    $key = hash('sha256', $url);
    if (isset($cache[$key]) && time() - (int) $cache[$key]['ts'] < $ttl
        && is_array($cache[$key]['data'] ?? null)) {
        return $cache[$key]['data'];
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25,
        CURLOPT_USERAGENT => 'Skillzversity-Aegis/1.1']);
    $resp = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code !== 200 || !$resp) return null;
    $data = json_decode($resp, true);
    if (!is_array($data)) return null;
    // Keep the cache bounded: core + a handful of plugins.
    if (count($cache) > 40) $cache = array_slice($cache, -20, null, true);
    $cache[$key] = ['ts' => time(), 'url' => $url, 'data' => $data];
    aegis_write_json('checksums-cache.json', $cache);
    return $data;
}
function aegis_known_good_scan(string $home, string $docroot): array {
    $report = ['checked' => aegis_iso(), 'core' => null, 'plugins' => [],
               'themes' => [], 'malware' => ['files_scanned' => 0, 'critical' => [], 'review' => []],
               'unverified' => []];
    // --- Core checksums ---
    $versionPhp = (string) @file_get_contents($docroot . '/wp-includes/version.php');
    $wpVersion = preg_match("/\\\$wp_version\\s*=\\s*'([^']+)'/", $versionPhp, $m) ? $m[1] : '';
    $coreData = $wpVersion !== '' ? aegis_fetch_json_cached(
        'https://api.wordpress.org/core/checksums/1.0/?version=' . urlencode($wpVersion) . '&locale=en_US') : null;
    if (is_array($coreData) && !empty($coreData['checksums']) && is_array($coreData['checksums'])) {
        $modified = []; $missing = []; $missingBundled = []; $checked = 0;
        foreach ($coreData['checksums'] as $rel => $md5) {
            $path = $docroot . '/' . $rel;
            if (!is_file($path)) {
                if (str_starts_with($rel, 'wp-content/')) $missingBundled[] = $rel;
                else $missing[] = $rel;
                continue;
            }
            $checked++;
            if (!hash_equals((string) $md5, (string) hash_file('md5', $path))) $modified[] = $rel;
        }
        // Extra PHP inside core dirs that wordpress.org does not ship.
        $extra = [];
        foreach (['wp-admin', 'wp-includes'] as $dir) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
                $docroot . '/' . $dir, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if (!$f->isFile() || !preg_match('/\.php$/i', $f->getFilename())) continue;
                $rel = substr($f->getPathname(), strlen($docroot) + 1);
                if (!isset($coreData['checksums'][$rel])) $extra[] = $rel;
            }
        }
        $report['core'] = ['version' => $wpVersion, 'files_checked' => $checked,
            'modified' => $modified, 'missing' => $missing,
            'missing_bundled_optional_count' => count($missingBundled),
            'missing_bundled_optional_sample' => array_slice($missingBundled, 0, 10),
            'extra_php' => $extra,
            'source' => 'api.wordpress.org core checksums'];
        if ($modified || $missing || $extra) {
            aegis_incident('critical', 'core_checksum_mismatch',
                'WordPress core files do not match wordpress.org checksums',
                'Modified: ' . implode(', ', array_slice($modified, 0, 10))
                . ' Missing: ' . implode(', ', array_slice($missing, 0, 10))
                . ' Extra PHP: ' . implode(', ', array_slice($extra, 0, 10))
                . '. Reinstall core from wordpress.org or restore from backup; do not trust these files.',
                'core-checksum:' . hash('sha256', json_encode([$modified, $missing, $extra])),
                ['modified' => $modified, 'missing' => $missing, 'extra_php' => $extra]);
        }
    } else {
        $report['core'] = ['version' => $wpVersion, 'unverified' => true,
            'note' => 'Core checksums could not be fetched; core integrity unverified this run.'];
        $report['unverified'][] = 'wordpress-core';
    }
    // --- Plugin checksums (wordpress.org) or custom baseline label ---
    $pluginDirs = glob($docroot . '/wp-content/plugins/*', GLOB_ONLYDIR) ?: [];
    foreach ($pluginDirs as $dir) {
        $slug = basename($dir);
        $version = '';
        foreach (glob($dir . '/*.php') ?: [] as $main) {
            $head = (string) file_get_contents($main, false, null, 0, 8192);
            if (preg_match('/^\s*\*?\s*Version:\s*([0-9][^\s]*)/mi', $head, $vm)
                && preg_match('/Plugin Name:/i', $head)) { $version = trim($vm[1]); break; }
        }
        $entry = ['slug' => $slug, 'version' => $version];
        if ($version === '') {
            $entry['status'] = 'no_main_plugin_file';
            $entry['note'] = 'No plugin header found (leftover or partial directory); heuristic scan still applies.';
            $report['unverified'][] = 'plugin:' . $slug;
            $report['plugins'][] = $entry;
            continue;
        }
        $data = aegis_fetch_json_cached('https://downloads.wordpress.org/plugin-checksums/'
            . urlencode($slug) . '/' . urlencode($version) . '.json');
        if (!is_array($data) || empty($data['files']) || !is_array($data['files'])) {
            $entry['status'] = 'custom_or_not_on_wordpress_org';
            $entry['note'] = 'No wordpress.org checksums; covered by Aegis integrity baseline + heuristics.';
            $report['plugins'][] = $entry;
            continue;
        }
        $modified = []; $missing = []; $checked = 0;
        foreach ($data['files'] as $rel => $hashes) {
            if (!preg_match('/\.(php|js|html?|htaccess)$/i', $rel) && basename($rel) !== '.htaccess') continue;
            $path = $dir . '/' . $rel;
            if (!is_file($path)) { $missing[] = $rel; continue; }
            $checked++;
            $expected = is_array($hashes) ? (string) ($hashes['sha256'] ?? '') : '';
            if ($expected !== '' && !hash_equals($expected, (string) hash_file('sha256', $path))) {
                $modified[] = $rel;
            }
        }
        $extraPhp = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (!$f->isFile() || !preg_match('/\.php$/i', $f->getFilename())) continue;
            $rel = substr($f->getPathname(), strlen($dir) + 1);
            if (!isset($data['files'][$rel])) $extraPhp[] = $rel;
            if (count($extraPhp) >= 20) break;
        }
        $entry += ['status' => ($modified || $extraPhp) ? 'mismatch' : 'verified',
                   'files_checked' => $checked, 'modified' => $modified,
                   'missing' => array_slice($missing, 0, 20), 'extra_php' => $extraPhp,
                   'source' => 'downloads.wordpress.org plugin checksums'];
        if ($modified || $extraPhp) {
            aegis_incident('critical', 'plugin_checksum_mismatch',
                'Plugin files do not match wordpress.org: ' . $slug,
                'Modified: ' . implode(', ', array_slice($modified, 0, 10))
                . ' Extra PHP: ' . implode(', ', array_slice($extraPhp, 0, 10))
                . '. Reinstall this plugin from wordpress.org; do not trust these files.',
                'plugin-checksum:' . $slug . ':' . hash('sha256', json_encode([$modified, $extraPhp])),
                ['slug' => $slug, 'modified' => $modified, 'extra_php' => $extraPhp]);
        }
        $report['plugins'][] = $entry;
    }
    // --- Themes: custom theme via baseline; no wp.org theme checksum API used ---
    foreach (glob($docroot . '/wp-content/themes/*', GLOB_ONLYDIR) ?: [] as $dir) {
        $report['themes'][] = ['slug' => basename($dir), 'status' => 'custom_baseline',
            'note' => 'Covered by Aegis integrity baseline + heuristics.'];
    }
    // --- Malware heuristics over executable code ---
    $scanRoots = [$docroot . '/wp-content/plugins', $docroot . '/wp-content/themes',
                  $docroot . '/wp-content/mu-plugins', $docroot . '/agents',
                  $docroot . '/eden', $docroot . '/store', $docroot . '/mail-app',
                  $docroot . '/studio'];
    foreach ($scanRoots as $root) {
        if (!is_dir($root)) continue;
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (!$f->isFile() || !preg_match('/\.php$/i', $f->getFilename())) continue;
            $path = $f->getPathname();
            // Wordfence ships signature strings; Aegis guard contains the
            // pattern labels. Both are integrity/checksum covered instead.
            if (str_contains($path, '/plugins/wordfence/')) continue;
            if (str_ends_with($path, '/mu-plugins/sv-aegis.php')) continue;
            if ($f->getSize() > 1048576) continue;
            $report['malware']['files_scanned']++;
            $findings = aegis_malware_scan_content((string) file_get_contents($path), $path);
            foreach ($findings as $finding) {
                $bucket = $finding['severity'] === 'critical' ? 'critical' : 'review';
                if (count($report['malware'][$bucket]) < 100) $report['malware'][$bucket][] = $finding;
                if ($bucket === 'critical') {
                    aegis_incident('critical', 'malware_heuristic',
                        'Possible malware pattern in ' . basename($path),
                        $finding['pattern'] . ' in ' . $path
                        . '. Quarantine is queued for approval; the file was not auto-removed '
                        . 'because removing plugin/core code can break the site.',
                        'malware:' . hash('sha256', $path . $finding['pattern']),
                        ['path' => $path, 'pattern' => $finding['pattern']]);
                    aegis_approval_create('quarantine_file', ['path' => $path],
                        'Quarantine possible malware file ' . $path . ' (' . $finding['pattern'] . ').', 'high');
                }
            }
        }
    }
    aegis_write_json('scan-report.json', $report);
    return $report;
}

if (($mode === 'full' || $mode === 'scan') && !empty($cfg['features']['known_good_scan'])) {
    $scan = aegis_known_good_scan($home, $docroot);
    $summary['known_good_scan'] = [
        'core' => is_array($scan['core']) ? array_intersect_key($scan['core'],
            array_flip(['version', 'files_checked', 'modified', 'missing', 'extra_php', 'unverified'])) : null,
        'plugins_verified' => count(array_filter($scan['plugins'], fn($x) => ($x['status'] ?? '') === 'verified')),
        'plugins_mismatch' => count(array_filter($scan['plugins'], fn($x) => ($x['status'] ?? '') === 'mismatch')),
        'plugins_custom' => count(array_filter($scan['plugins'], fn($x) => ($x['status'] ?? '') === 'custom_or_not_on_wordpress_org')),
        'malware_files_scanned' => $scan['malware']['files_scanned'],
        'malware_critical' => count($scan['malware']['critical']),
        'malware_review' => count($scan['malware']['review']),
        'unverified' => $scan['unverified'],
    ];
    if ($summary['known_good_scan']['malware_critical'] > 0) $summary['findings'][] = 'malware_heuristic';
}

aegis_write_json('backups.json', $backupReport);
aegis_write_json('last-run.json', $summary + ['finished' => aegis_iso()]);
aegis_audit('collector.run', ['mode' => $mode, 'findings' => $summary['findings']]);
echo json_encode($summary, JSON_PRETTY_PRINT) . "\n";
