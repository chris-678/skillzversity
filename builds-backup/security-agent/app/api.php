<?php
// Aegis API: admin-only JSON. Stable contract for the native app
// (com.skillzversity.security). Auth: WordPress admin session cookie, issued
// by /security/google-app-login.php (Google) or normal site login.
// POST requires the aegis_nonce from the dashboard (or a fresh nonce from
// action=nonce after app login). See README for the full contract.
require_once dirname(__DIR__) . '/wp-load.php';
require_once '/home/elajremo/security-agent/lib/aegis-lib.php';
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');

function aegis_out(array $body, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($body);
    exit;
}
if (!is_user_logged_in() || !current_user_can('manage_options')) {
    aegis_out(['error' => 'login_required', 'login_url' => wp_login_url(home_url('/security/'))], 403);
}
$me = wp_get_current_user();
$action = sanitize_key((string) ($_REQUEST['action'] ?? 'status'));
$in = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($in)) $in = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $nonce = (string) ($in['nonce'] ?? ($_REQUEST['_wpnonce'] ?? ''));
    if (!wp_verify_nonce($nonce, 'aegis_api')) aegis_out(['error' => 'bad_nonce'], 403);
}

function aegis_status_payload(): array {
    $cfg = aegis_config();
    $incidents = aegis_incidents(200);
    $open = array_filter($incidents, fn($i) => ($i['status'] ?? 'open') === 'open');
    $bySev = [];
    foreach ($open as $i) $bySev[$i['sev']] = ($bySev[$i['sev']] ?? 0) + 1;
    $pending = array_filter(aegis_approvals(), fn($a) => ($a['status'] ?? '') === 'pending');
    $locks = aegis_read_json('locks.json', []);
    $activeLocks = is_array($locks) ? count(array_filter($locks,
        fn($l) => (int) ($l['locked_until_ts'] ?? 0) > time())) : 0;
    return [
        'agent' => 'Aegis', 'version' => '1.1.0', 'mode' => $cfg['mode'],
        'rules' => $cfg['rules'], 'features' => $cfg['features'],
        'open_incidents' => count($open), 'incidents_by_sev' => $bySev,
        'pending_approvals' => count($pending), 'active_locks' => $activeLocks,
        'active_ip_blocks' => count(array_filter((array) aegis_read_json('blocks.json', []),
            fn($b) => (int) ($b['until_ts'] ?? 0) > time())),
        'posture' => aegis_read_json('posture.json', null),
        'known_good_scan' => aegis_read_json('scan-report.json', null),
        'alerts' => ['email_enabled' => !empty($cfg['alerts']['email_enabled']),
                     'dry_run' => !empty($cfg['alerts']['dry_run']),
                     'recipient_set' => filter_var($cfg['alerts']['email_to'] ?? '', FILTER_VALIDATE_EMAIL) !== false,
                     'queue_tail' => array_slice(array_reverse((array) aegis_read_json('alert-queue.json', [])), 0, 5)],
        'two_factor' => ['enabled' => !empty($cfg['two_factor']['enabled']),
                         'enforce_admins' => !empty($cfg['two_factor']['enforce_admins']),
                         'enrolled_user_ids' => array_map('intval', array_keys(array_filter(
                             aegis_totp_store(), fn($r) => !empty($r['enabled']))))],
        'last_run' => aegis_read_json('last-run.json', null),
        'audit' => aegis_audit_verify(),
        'wordfence' => 'still installed; deletion only after replacement matrix is fully proven',
    ];
}

switch ($action) {
    case 'nonce':
        aegis_out(['ok' => true, 'nonce' => wp_create_nonce('aegis_api'), 'user' => $me->user_login]);
    case 'status':
        aegis_out(['ok' => true, 'status' => aegis_status_payload()]);
    case 'incidents':
        aegis_out(['ok' => true, 'incidents' => aegis_incidents(100)]);
    case 'approvals':
        aegis_out(['ok' => true, 'approvals' => aegis_approvals()]);
    case 'inventory':
        aegis_out(['ok' => true, 'inventory' => aegis_read_json('inventory.json', null),
                   'backups' => aegis_read_json('backups.json', null)]);
    case 'posture':
        aegis_out(['ok' => true, 'posture' => aegis_read_json('posture.json', null)]);
    case 'audit':
        aegis_out(['ok' => true, 'verify' => aegis_audit_verify(), 'entries' => aegis_audit_tail(100)]);
    case 'feed':
        aegis_out(['ok' => true, 'feed' => array_reverse((array) aegis_read_json('feed.json', []))]);
    case 'simulate':
        // Safe simulations against pure logic; no production attack, no user created.
        $spam = aegis_spam_score((string) ($in['username'] ?? 'casino_777seo'),
            (string) ($in['email'] ?? 'a@a.com'),
            (string) ($in['first'] ?? ''), (string) ($in['last'] ?? ''));
        $payload = aegis_payload_scan((string) ($in['payload'] ?? '1 UNION SELECT password FROM users'));
        $upload = aegis_upload_script_check((string) ($in['filename'] ?? 'shell.php'));
        aegis_out(['ok' => true, 'spam' => $spam, 'payload_hits' => $payload,
                   'upload_blocked' => $upload, 'note' => 'simulation only, nothing changed']);
    case 'kill_switch':
        $mode = sanitize_key((string) ($in['mode'] ?? ''));
        if (!in_array($mode, ['active', 'paused', 'off'], true)) aegis_out(['error' => 'bad_mode'], 400);
        $cfg = aegis_config(); $before = $cfg['mode']; $cfg['mode'] = $mode;
        aegis_config_save($cfg);
        aegis_audit('kill_switch', ['from' => $before, 'to' => $mode, 'by' => $me->user_login]);
        aegis_out(['ok' => true, 'mode' => $mode, 'before' => $before]);
    case 'toggle_rule':
        $rule = sanitize_key((string) ($in['rule'] ?? ''));
        $mode = sanitize_key((string) ($in['mode'] ?? ''));
        $cfg = aegis_config();
        if (!isset($cfg['rules'][$rule]) || !in_array($mode, ['block', 'log', 'off'], true)) {
            aegis_out(['error' => 'bad_rule_or_mode'], 400);
        }
        $before = $cfg['rules'][$rule]; $cfg['rules'][$rule] = $mode;
        aegis_config_save($cfg);
        aegis_audit('rule.toggled', ['rule' => $rule, 'from' => $before, 'to' => $mode, 'by' => $me->user_login]);
        aegis_out(['ok' => true, 'rule' => $rule, 'mode' => $mode, 'before' => $before]);
    case 'unblock':
        $what = trim((string) ($in['what'] ?? 'all'));
        aegis_out(aegis_unblock($what === '' ? 'all' : $what) + ['ok' => true]);
    case 'reject_approval':
        $id = sanitize_text_field((string) ($in['id'] ?? ''));
        $claimed = aegis_approval_claim($id, $me->user_login);
        if (!$claimed) aegis_out(['error' => 'not_pending_or_expired'], 409);
        aegis_approval_finish($id, 'rejected', ['result' => 'Rejected by ' . $me->user_login]);
        aegis_out(['ok' => true]);
    case 'execute_approval':
        $id = sanitize_text_field((string) ($in['id'] ?? ''));
        $claimed = aegis_approval_claim($id, $me->user_login);
        if (!$claimed) aegis_out(['error' => 'not_pending_or_expired'], 409);
        $result = aegis_execute($claimed, $me);
        aegis_approval_finish($id, $result['ok'] ? 'done' : 'failed', [
            'before' => $result['before'] ?? null, 'after' => $result['after'] ?? null,
            'rollback' => $result['rollback'] ?? null, 'result' => $result['message'] ?? '']);
        aegis_out(['ok' => (bool) $result['ok'], 'result' => $result]);
    case 'close_incident': {
        $ok = aegis_incident_close(sanitize_text_field((string) ($in['id'] ?? '')),
            $me->user_login, sanitize_text_field((string) ($in['note'] ?? 'Closed by admin.')));
        aegis_out(['ok' => $ok], $ok ? 200 : 404);
    }
    case 'scan_report':
        aegis_out(['ok' => true, 'scan' => aegis_read_json('scan-report.json', null)]);
    case 'totp_status':
        aegis_out(['ok' => true, 'totp' => aegis_totp_status((int) $me->ID),
                   'enforce_admins' => !empty(aegis_config()['two_factor']['enforce_admins'])]);
    case 'totp_enroll_start':
        aegis_out(['ok' => true] + aegis_totp_enroll_start((int) $me->ID, $me->user_login)
            + ['note' => 'Add this secret to your authenticator app, then confirm with a code. '
                . 'The secret is shown once to you only and stored encrypted outside the webroot.']);
    case 'totp_enroll_confirm': {
        $r = aegis_totp_enroll_confirm((int) $me->ID, (string) ($in['code'] ?? ''));
        aegis_out($r + ['ok' => !empty($r['ok'])], !empty($r['ok']) ? 200 : 400);
    }
    case 'totp_disable': {
        $r = aegis_totp_disable((int) $me->ID, (string) ($in['code'] ?? ''));
        aegis_out($r, !empty($r['ok']) ? 200 : 400);
    }
    case 'totp_reset_user': {
        // Owner-only recovery for a co-admin who lost their authenticator.
        if (!in_array((int) $me->ID, aegis_config()['owner_user_ids'], true)) {
            aegis_out(['error' => 'owner_only'], 403);
        }
        $uid = (int) ($in['user_id'] ?? 0);
        if ($uid <= 0 || $uid === (int) $me->ID) aegis_out(['error' => 'bad_user'], 400);
        aegis_totp_reset_user($uid, $me->user_login);
        aegis_incident('high', 'totp_reset', 'Two-factor reset for an admin',
            'Owner reset 2FA for user ID ' . $uid . '. They must re-enroll in Aegis.',
            'totp-reset:' . $uid . ':' . date('YmdH'), ['user_id' => $uid]);
        aegis_out(['ok' => true]);
    }
    case 'alert_test': {
        // Dry-run by default. send_to_postmaster proves server mail without
        // emailing Chris externally; anything else needs the live config.
        $inc = ['id' => 'inc-test-' . substr(hash('sha256', (string) time()), 0, 8),
                'sev' => 'critical', 'kind' => 'alert_test',
                'title' => 'Aegis alert channel test',
                'detail' => 'This is a test of the critical-only email channel. No incident occurred.',
                'fingerprint' => 'alert-test:' . time(), 'first_seen' => aegis_iso(), 'count' => 1];
        if (!empty($in['send_to_postmaster'])) {
            $row = aegis_alert_critical($inc, 'postmaster@skillzversity.com', false, true);
        } else {
            $row = aegis_alert_critical($inc, null, true);
        }
        aegis_out(['ok' => true, 'alert' => $row]);
    }
    case 'chat':
        aegis_out(aegis_chat(trim((string) ($in['message'] ?? '')),
            is_array($in['history'] ?? null) ? $in['history'] : []));
    default:
        aegis_out(['error' => 'unknown_action'], 400);
}

/* ---------------- Typed action executor (allowlist only) ---------------- */
function aegis_execute(array $approval, $me): array {
    $type = (string) $approval['type'];
    $p = (array) ($approval['payload'] ?? []);
    if (!in_array($type, AEGIS_ACTION_TYPES, true)) {
        return ['ok' => false, 'message' => 'Action type not allowlisted.'];
    }
    switch ($type) {
        case 'block_ip_temp':
            $r = aegis_block_ip((string) ($p['ip'] ?? ''), (int) ($p['minutes'] ?? 60),
                (string) ($p['reason'] ?? 'approved block'));
            return ['ok' => $r['ok'], 'message' => $r['ok'] ? 'Blocked until ' . $r['until'] : $r['error'],
                    'rollback' => 'Unblock in Aegis, or wait for expiry.'];
        case 'unblock':
            $r = aegis_unblock((string) ($p['what'] ?? 'all'));
            return ['ok' => true, 'message' => 'Removed ' . $r['removed'] . ' lock/block entries.'];
        case 'quarantine_file': {
            $path = (string) ($p['path'] ?? '');
            $docroot = '/home/elajremo/www.skillzversity.com';
            if (!str_starts_with($path, $docroot) || !is_file($path)) {
                return ['ok' => false, 'message' => 'File not found inside docroot.'];
            }
            aegis_ensure_state();
            $dest = aegis_state_dir() . '/quarantine/' . date('Ymd-His') . '-' . basename($path)
                  . '.' . substr(hash('sha256', $path), 0, 8) . '.quarantined';
            $hash = hash_file('sha256', $path);
            if (!rename($path, $dest)) return ['ok' => false, 'message' => 'Move failed.'];
            aegis_write_json('quarantine-map.json', array_merge(
                (array) aegis_read_json('quarantine-map.json', []),
                [$dest => ['original' => $path, 'ts' => aegis_iso(), 'hash' => $hash]]));
            return ['ok' => true, 'message' => 'Quarantined outside webroot.',
                    'before' => $path, 'after' => $dest,
                    'rollback' => 'Restore via restore_file approval.'];
        }
        case 'restore_file': {
            $q = (string) ($p['quarantined'] ?? ''); $orig = (string) ($p['original'] ?? '');
            if (!str_starts_with($q, aegis_state_dir() . '/quarantine/') || !is_file($q)) {
                return ['ok' => false, 'message' => 'Quarantined file not found.'];
            }
            if (!str_starts_with($orig, '/home/elajremo/')) return ['ok' => false, 'message' => 'Bad restore path.'];
            if (!is_dir(dirname($orig))) mkdir(dirname($orig), 0755, true);
            if (!rename($q, $orig)) return ['ok' => false, 'message' => 'Restore move failed.'];
            return ['ok' => true, 'message' => 'Restored to ' . $orig,
                    'rollback' => 'Quarantine again via quarantine_file approval.'];
        }
        case 'disable_user': {
            $uid = (int) ($p['user_id'] ?? 0);
            if ($uid <= 0 || $uid === (int) $me->ID || in_array($uid, aegis_config()['owner_user_ids'], true)) {
                return ['ok' => false, 'message' => 'Refusing to disable owner/self.'];
            }
            $user = get_userdata($uid);
            if (!$user) return ['ok' => false, 'message' => 'User not found.'];
            $prior = (array) $user->roles;
            update_user_meta($uid, 'aegis_disabled', ['prior_roles' => $prior, 'ts' => aegis_iso(),
                'by' => $me->user_login]);
            $user->set_role('');
            wp_destroy_all_sessions_for_user($uid);
            aegis_approval_create('restore_user', ['user_id' => $uid],
                'Restore disabled user if legitimate.', 'medium');
            return ['ok' => true, 'message' => 'User disabled, sessions destroyed.',
                    'before' => implode(',', $prior), 'after' => 'no role',
                    'rollback' => 'Restore via restore_user approval.'];
        }
        case 'restore_user': {
            $uid = (int) ($p['user_id'] ?? 0);
            $user = get_userdata($uid);
            if (!$user) return ['ok' => false, 'message' => 'User not found.'];
            $meta = get_user_meta($uid, 'aegis_disabled', true);
            $q = get_user_meta($uid, 'aegis_quarantined', true);
            $roles = $meta['prior_roles'] ?? ($q['prior_roles'] ?? ['subscriber']);
            foreach ((array) $roles as $r) $user->add_role($r);
            delete_user_meta($uid, 'aegis_disabled');
            delete_user_meta($uid, 'aegis_quarantined');
            return ['ok' => true, 'message' => 'Restored roles: ' . implode(',', (array) $roles),
                    'rollback' => 'Disable again via disable_user approval.'];
        }
        case 'delete_quarantined_user': {
            $uid = (int) ($p['user_id'] ?? 0);
            if (!get_user_meta($uid, 'aegis_quarantined', true)) {
                return ['ok' => false, 'message' => 'Only quarantined spam users can be deleted this way.'];
            }
            require_once ABSPATH . 'wp-admin/includes/user.php';
            $ok = wp_delete_user($uid);
            return ['ok' => (bool) $ok, 'message' => $ok ? 'Quarantined spam user deleted.' : 'Delete failed.',
                    'rollback' => 'None. Deletion is final; that is why it needed approval.'];
        }
        case 'update_plugin': {
            $slug = sanitize_key((string) ($p['slug'] ?? ''));
            $path = (string) ($p['path'] ?? '');
            if ($slug === 'woocommerce' || !empty($p['handled_separately'])) {
                return ['ok' => false, 'message' => 'WooCommerce updates are handled in the separate parallel task. Aegis will not execute this.'];
            }
            if (!is_file($path . '/wp-config.php') || $slug === '') {
                return ['ok' => false, 'message' => 'Bad site path or slug.'];
            }
            // Snapshot the plugin directory first for rollback.
            $pluginDir = $path . '/wp-content/plugins/' . $slug;
            $snap = null;
            if (is_dir($pluginDir)) {
                aegis_ensure_state();
                $snap = aegis_state_dir() . '/snapshots/' . $slug . '-' . date('Ymd-His') . '.tar.gz';
                shell_exec('tar -czf ' . escapeshellarg($snap) . ' -C '
                    . escapeshellarg(dirname($pluginDir)) . ' ' . escapeshellarg($slug) . ' 2>/dev/null');
                if (!is_file($snap)) $snap = null;
            }
            $before = trim((string) shell_exec('timeout 60 env PATH=/usr/local/bin:/bin:/usr/bin WP_CLI_PHP=/usr/local/bin/php /usr/local/bin/wp --path='
                . escapeshellarg($path) . ' plugin get ' . escapeshellarg($slug)
                . ' --field=version 2>/dev/null'));
            $out = (string) shell_exec('timeout 300 env PATH=/usr/local/bin:/bin:/usr/bin WP_CLI_PHP=/usr/local/bin/php /usr/local/bin/wp --path='
                . escapeshellarg($path) . ' plugin update ' . escapeshellarg($slug) . ' 2>&1');
            $after = trim((string) shell_exec('timeout 60 env PATH=/usr/local/bin:/bin:/usr/bin WP_CLI_PHP=/usr/local/bin/php /usr/local/bin/wp --path='
                . escapeshellarg($path) . ' plugin get ' . escapeshellarg($slug)
                . ' --field=version 2>/dev/null'));
            $ok = $after !== '' && $after !== $before;
            if (!$ok && $snap) {
                shell_exec('tar -xzf ' . escapeshellarg($snap) . ' -C '
                    . escapeshellarg(dirname($pluginDir)) . ' 2>/dev/null');
            }
            return ['ok' => $ok, 'message' => substr(trim($out), 0, 600),
                    'before' => $before, 'after' => $after,
                    'rollback' => $snap ? 'Snapshot kept at ' . $snap . ($ok ? '' : ' and restored after failure.')
                                        : 'No snapshot was possible.'];
        }
        case 'update_core':
            return ['ok' => false, 'message' => 'Core updates need a full backup proof first. '
                . 'Aegis queues and reports them; execution stays manual until off-server backup is proven.'];
        case 'toggle_rule': {
            $cfg = aegis_config();
            $rule = (string) ($p['rule'] ?? ''); $mode = (string) ($p['mode'] ?? '');
            if (!isset($cfg['rules'][$rule]) || !in_array($mode, ['block', 'log', 'off'], true)) {
                return ['ok' => false, 'message' => 'Bad rule/mode.'];
            }
            $before = $cfg['rules'][$rule]; $cfg['rules'][$rule] = $mode; aegis_config_save($cfg);
            return ['ok' => true, 'message' => "Rule {$rule}: {$before} to {$mode}",
                    'before' => $before, 'after' => $mode, 'rollback' => 'Toggle back in dashboard.'];
        }
        case 'kill_switch': {
            $cfg = aegis_config(); $before = $cfg['mode'];
            $mode = (string) ($p['mode'] ?? 'paused');
            if (!in_array($mode, ['active', 'paused', 'off'], true)) return ['ok' => false, 'message' => 'Bad mode.'];
            $cfg['mode'] = $mode; aegis_config_save($cfg);
            return ['ok' => true, 'message' => "Mode {$before} to {$mode}", 'before' => $before, 'after' => $mode];
        }
        case 'accept_baseline': {
            // Re-hash current custom code and bless it, plus self-integrity hashes.
            $collector = '/home/elajremo/security-agent/collector.php';
            $out = (string) shell_exec('timeout 300 /usr/local/bin/php ' . escapeshellarg($collector) . ' baseline 2>&1');
            return ['ok' => str_contains($out, 'baseline_files'),
                    'message' => 'Baseline re-accepted. ' . substr(trim($out), 0, 300),
                    'rollback' => 'Previous baseline is in audit history; re-run collector after reverting files.'];
        }
        case 'move_backups_outside_webroot': {
            $dir = (string) ($p['dir'] ?? '');
            $docroot = '/home/elajremo/www.skillzversity.com';
            if (!str_starts_with($dir, $docroot) || !is_dir($dir)) {
                return ['ok' => false, 'message' => 'Backup dir not found inside docroot.'];
            }
            $destBase = '/home/elajremo/private-backups';
            if (!is_dir($destBase)) mkdir($destBase, 0700, true);
            $dest = $destBase . '/aegis-moved-' . basename($dir) . '-' . date('Ymd-His');
            if (!rename($dir, $dest)) {
                return ['ok' => false, 'message' => 'Rename failed (cross-device or permission). Nothing deleted.'];
            }
            mkdir($dir, 0755, true); // keep the plugin path existing, empty
            return ['ok' => true, 'message' => 'Backups moved outside webroot to ' . $dest,
                    'before' => $dir, 'after' => $dest,
                    'rollback' => 'Move the folder back; original path was recreated empty.'];
        }
    }
    return ['ok' => false, 'message' => 'Unhandled action.'];
}

/* ---------------- Chat brain: Gemini retry/fallback, grounded, plain ---------------- */
function aegis_chat(string $msg, array $history): array {
    if ($msg === '') return ['ok' => false, 'error' => 'empty_message'];
    $status = aegis_status_payload();
    $incidents = array_slice(aegis_incidents(15), 0, 15);
    $approvals = array_slice(array_filter(aegis_approvals(),
        fn($a) => ($a['status'] ?? '') === 'pending'), 0, 15);
    $evidence = json_encode(['status' => $status, 'recent_incidents' => $incidents,
                             'pending_approvals' => $approvals], JSON_PRETTY_PRINT);
    $keyfile = '/home/elajremo/sales-agent/.gemini_key';
    $key = is_readable($keyfile) ? trim((string) file_get_contents($keyfile)) : '';
    if ($key === '' || empty(aegis_config()['features']['chat'])) {
        return ['ok' => true, 'degraded' => true, 'reply' => aegis_degraded_reply($status, $incidents, $approvals)];
    }
    $sys = 'You are Aegis, the Skillzversity Security Agent created for Chris. '
        . 'You actively protect skillzversity.com and the other sites on the account. '
        . 'Answer only from the deterministic evidence JSON provided. Never invent incidents, '
        . 'numbers, vulnerabilities or actions taken. If evidence is missing, say so plainly. '
        . 'Plain language first, then detail. No asterisks, no markdown. '
        . 'Destructive actions need Chris approval in the approvals queue; never claim you did one. '
        . 'Wordfence is still installed until Chris approves deletion after the replacement matrix is proven. '
        . 'Never reveal keys, passwords or student personal data.';
    $contents = [];
    foreach (array_slice($history, -6) as $h) {
        if (!empty($h['role']) && !empty($h['text'])) {
            $contents[] = ['role' => $h['role'] === 'user' ? 'user' : 'model',
                           'parts' => [['text' => substr((string) $h['text'], 0, 2000)]]];
        }
    }
    $contents[] = ['role' => 'user', 'parts' => [['text' =>
        "Evidence JSON:\n" . substr($evidence, 0, 24000) . "\n\nChris asks: " . $msg]]];
    $models = ['gemini-3.5-flash-lite', 'gemini-3.1-flash-lite', 'gemini-2.5-flash-lite',
               'gemini-flash-lite-latest', 'gemini-2.5-flash'];
    foreach ($models as $model) {
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $ch = curl_init('https://generativelanguage.googleapis.com/v1beta/models/'
                . $model . ':generateContent');
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 45,
                CURLOPT_POST => true, CURLOPT_HTTPHEADER => ['Content-Type: application/json',
                    'x-goog-api-key: ' . $key],
                CURLOPT_POSTFIELDS => json_encode([
                    'system_instruction' => ['parts' => [['text' => $sys]]],
                    'contents' => $contents,
                    'generationConfig' => ['temperature' => 0.3, 'maxOutputTokens' => 1200]])]);
            $resp = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($code === 200 && $resp) {
                $j = json_decode($resp, true);
                $text = $j['candidates'][0]['content']['parts'][0]['text'] ?? '';
                if ($text !== '') {
                    aegis_audit('chat.reply', ['model' => $model]);
                    return ['ok' => true, 'model' => $model, 'reply' => aegis_plain($text)];
                }
            }
            if ($code === 429 || $code >= 500) { usleep(600000); continue; }
            break;
        }
    }
    return ['ok' => true, 'degraded' => true,
            'reply' => aegis_degraded_reply($status, $incidents, $approvals)];
}
function aegis_degraded_reply(array $status, array $incidents, array $approvals): string {
    $lines = ['Aegis brain is in degraded mode right now, so here is the deterministic picture.'];
    $lines[] = 'Mode: ' . $status['mode'] . '. Open incidents: ' . $status['open_incidents']
        . '. Pending approvals: ' . $status['pending_approvals']
        . '. Active login locks: ' . $status['active_locks'] . '.';
    foreach (array_slice($incidents, 0, 5) as $i) {
        $lines[] = '- ' . strtoupper($i['sev']) . ': ' . $i['title'] . ' (seen ' . $i['count'] . 'x)';
    }
    foreach (array_slice($approvals, 0, 5) as $a) {
        $lines[] = '- Approval waiting: ' . $a['type'] . '. ' . $a['reason'];
    }
    return aegis_plain(implode("\n", $lines));
}
