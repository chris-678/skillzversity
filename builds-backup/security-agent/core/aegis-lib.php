<?php
// Aegis, Skillzversity Security Agent: shared core library.
// Deployed OUTSIDE the webroot at /home/elajremo/security-agent/lib/aegis-lib.php
// and included by the mu-plugin guard, the /security/ dashboard+API and the
// system-cron collector. No secrets in this file. The Gemini key is read
// server-side from the existing sales-agent key file at chat time only and
// is never copied, logged or returned.
declare(strict_types=1);

function aegis_state_dir(): string {
    $env = getenv('AEGIS_STATE_DIR');
    if (is_string($env) && $env !== '') return rtrim($env, '/');
    return '/home/elajremo/security-agent';
}
function aegis_ensure_state(): void {
    $d = aegis_state_dir();
    foreach (['', '/ratelimit', '/quarantine', '/snapshots', '/lib'] as $sub) {
        if (!is_dir($d . $sub)) @mkdir($d . $sub, 0700, true);
    }
}
function aegis_now(): int { return time(); }
function aegis_iso(?int $t = null): string { return gmdate('Y-m-d\TH:i:s\Z', $t ?? time()); }

function aegis_defaults(): array {
    return [
        'mode' => 'active', // active | paused (log only) | off (inert)
        'owner_user_ids' => [1],
        'allowlist_ips' => [],
        'rules' => [
            'sqli' => 'block', 'xss' => 'block', 'traversal' => 'block',
            'rce' => 'block', 'upload_script' => 'block',
            'spam_registration' => 'block', 'login_lockout' => 'block',
            'rate_limit' => 'block', 'wp_exploit' => 'block',
            'xxe' => 'block', 'deserialization' => 'block',
        ],
        // Critical-only email alerts. Recipient lives only in the live
        // config.json outside the webroot, never in this repo. Empty
        // recipient or dry_run means queue-and-record, send nothing.
        'alerts' => [
            'email_enabled' => true, 'email_to' => '', 'dry_run' => true,
            'from' => 'postmaster@skillzversity.com',
            'cooldown_hours' => 6, 'max_per_day' => 5,
        ],
        'two_factor' => ['enabled' => true, 'enforce_admins' => false],
        'login' => ['account_ip_fails' => 5, 'ip_fails' => 25, 'window_minutes' => 30],
        'rate' => [
            'ajax_per_min' => 120, 'ajax_career_per_min' => 300,
            'rest_per_min' => 180, 'login_post_per_min' => 20,
            'register_per_hour' => 10, 'checkout_post_per_min' => 30,
        ],
        'spam' => ['reject_at' => 70, 'quarantine_at' => 45],
        'auto_quarantine_upload_php' => true,
        'features' => [
            'waf' => true, 'login_guard' => true, 'registration_guard' => true,
            'upload_guard' => true, 'drift_watch' => true, 'collector' => true,
            'chat' => true, 'mail_digest_watch' => true,
            'email_alerts' => true, 'two_factor' => true,
            'known_good_scan' => true,
        ],
    ];
}
function aegis_config(): array {
    $cfg = aegis_defaults();
    $f = aegis_state_dir() . '/config.json';
    if (is_readable($f)) {
        $j = json_decode((string) file_get_contents($f), true);
        if (is_array($j)) $cfg = array_replace_recursive($cfg, $j);
    }
    return $cfg;
}
function aegis_config_save(array $cfg): bool {
    aegis_ensure_state();
    $f = aegis_state_dir() . '/config.json';
    $tmp = $f . '.tmp' . getmypid();
    if (file_put_contents($tmp, json_encode($cfg, JSON_PRETTY_PRINT)) === false) return false;
    @chmod($tmp, 0600);
    return rename($tmp, $f);
}
function aegis_read_json(string $name, $default) {
    $f = aegis_state_dir() . '/' . $name;
    if (!is_readable($f)) return $default;
    $j = json_decode((string) file_get_contents($f), true);
    return $j === null ? $default : $j;
}
function aegis_write_json(string $name, $data): bool {
    aegis_ensure_state();
    $f = aegis_state_dir() . '/' . $name;
    $tmp = $f . '.tmp' . getmypid() . random_int(1000, 9999);
    if (file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT)) === false) return false;
    @chmod($tmp, 0600);
    return rename($tmp, $f);
}
/** Locked read-modify-write of a JSON state file. $fn receives data, returns [data, result]. */
function aegis_locked_json(string $name, $default, callable $fn) {
    aegis_ensure_state();
    $lockF = aegis_state_dir() . '/.lock-' . preg_replace('/[^a-z0-9_.-]/i', '_', $name);
    $lh = fopen($lockF, 'c');
    if ($lh) flock($lh, LOCK_EX);
    try {
        $data = aegis_read_json($name, $default);
        [$data, $result] = $fn($data);
        aegis_write_json($name, $data);
        return $result;
    } finally {
        if ($lh) { flock($lh, LOCK_UN); fclose($lh); }
    }
}

/** Append-only hash-chained audit log. Each entry hashes the previous hash. */
function aegis_audit(string $event, array $data = []): void {
    aegis_ensure_state();
    $dir = aegis_state_dir();
    $lh = fopen($dir . '/.lock-audit', 'c');
    if ($lh) flock($lh, LOCK_EX);
    try {
        $head = aegis_read_json('audit-head.json', ['seq' => 0, 'hash' => 'genesis']);
        $seq = (int) ($head['seq'] ?? 0) + 1;
        $entry = ['seq' => $seq, 'ts' => aegis_iso(), 'event' => $event,
                  'data' => $data, 'prev' => (string) ($head['hash'] ?? 'genesis')];
        $entry['hash'] = hash('sha256', $entry['prev'] . json_encode($entry));
        file_put_contents($dir . '/audit.jsonl', json_encode($entry) . "\n", FILE_APPEND);
        aegis_write_json('audit-head.json', ['seq' => $seq, 'hash' => $entry['hash']]);
    } finally {
        if ($lh) { flock($lh, LOCK_UN); fclose($lh); }
    }
}
function aegis_audit_tail(int $n = 100): array {
    $f = aegis_state_dir() . '/audit.jsonl';
    if (!is_readable($f)) return [];
    $lines = file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    $out = [];
    foreach (array_slice($lines, -$n) as $l) {
        $j = json_decode($l, true);
        if (is_array($j)) $out[] = $j;
    }
    return array_reverse($out);
}
function aegis_audit_verify(): array {
    $f = aegis_state_dir() . '/audit.jsonl';
    if (!is_readable($f)) return ['ok' => true, 'entries' => 0, 'note' => 'no audit log yet'];
    $prev = 'genesis'; $count = 0;
    foreach (file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $l) {
        $e = json_decode($l, true);
        if (!is_array($e) || ($e['prev'] ?? '') !== $prev) {
            return ['ok' => false, 'entries' => $count, 'broken_at_seq' => $e['seq'] ?? null];
        }
        $hash = $e['hash']; unset($e['hash']);
        if (!hash_equals($hash, hash('sha256', $prev . json_encode($e)))) {
            return ['ok' => false, 'entries' => $count, 'broken_at_seq' => $e['seq'] ?? null];
        }
        $prev = $hash; $count++;
    }
    return ['ok' => true, 'entries' => $count];
}

/** Incident store with fingerprint dedupe (24h) + alerts feed for high/critical. */
function aegis_incident(string $sev, string $kind, string $title, string $detail,
                        string $fingerprint, array $meta = []): array {
    $now = aegis_now();
    $inc = aegis_locked_json('incidents.json', [], function ($list) use ($sev, $kind, $title, $detail, $fingerprint, $meta, $now) {
        if (!is_array($list)) $list = [];
        foreach ($list as $i => $row) {
            if (($row['fingerprint'] ?? '') === $fingerprint && ($row['status'] ?? 'open') === 'open'
                && $now - (int) ($row['last_ts'] ?? 0) < 86400) {
                $list[$i]['count'] = (int) ($row['count'] ?? 1) + 1;
                $list[$i]['last_ts'] = $now;
                $list[$i]['last_seen'] = aegis_iso($now);
                return [$list, $list[$i]];
            }
        }
        $row = ['id' => 'inc-' . substr(hash('sha256', $fingerprint . $now), 0, 10),
                'sev' => $sev, 'kind' => $kind, 'title' => $title, 'detail' => $detail,
                'fingerprint' => $fingerprint, 'meta' => $meta, 'status' => 'open',
                'count' => 1, 'first_ts' => $now, 'last_ts' => $now,
                'first_seen' => aegis_iso($now), 'last_seen' => aegis_iso($now)];
        $list[] = $row;
        if (count($list) > 500) $list = array_slice($list, -500);
        return [$list, $row];
    });
    if (in_array($sev, ['high', 'critical'], true) && (int) ($inc['count'] ?? 1) === 1) {
        aegis_locked_json('feed.json', [], function ($feed) use ($inc) {
            if (!is_array($feed)) $feed = [];
            $feed[] = ['ts' => aegis_iso(), 'sev' => $inc['sev'], 'kind' => $inc['kind'],
                       'title' => $inc['title'], 'incident_id' => $inc['id']];
            return [array_slice($feed, -200), true];
        });
    }
    aegis_audit('incident.' . $kind, ['sev' => $sev, 'title' => $title, 'id' => $inc['id'] ?? null,
                                      'count' => $inc['count'] ?? 1]);
    // Critical-only email channel. Never let alerting break protection:
    // any failure is recorded in the queue, not thrown.
    if ($sev === 'critical' && (int) ($inc['count'] ?? 1) === 1 && is_array($inc)) {
        try { aegis_alert_critical($inc); } catch (Throwable $e) { /* queue/audit inside */ }
    }
    return is_array($inc) ? $inc : [];
}
function aegis_incident_close(string $id, string $by, string $note): bool {
    $found = aegis_locked_json('incidents.json', [], function ($list) use ($id, $by, $note) {
        if (!is_array($list)) return [[], false];
        foreach ($list as $i => $row) {
            if (($row['id'] ?? '') === $id) {
                $list[$i]['status'] = 'closed';
                $list[$i]['closed_by'] = $by;
                $list[$i]['closed_note'] = $note;
                $list[$i]['closed_at'] = aegis_iso();
                return [$list, true];
            }
        }
        return [$list, false];
    });
    if ($found) aegis_audit('incident.closed', ['id' => $id, 'by' => $by, 'note' => $note]);
    return (bool) $found;
}
function aegis_incidents(int $limit = 100): array {
    $list = aegis_read_json('incidents.json', []);
    if (!is_array($list)) return [];
    usort($list, fn($a, $b) => ((int) ($b['last_ts'] ?? 0)) <=> ((int) ($a['last_ts'] ?? 0)));
    return array_slice($list, 0, $limit);
}

/** Typed approval queue. Destructive or irreversible work waits here. */
const AEGIS_ACTION_TYPES = ['block_ip_temp', 'unblock', 'quarantine_file', 'restore_file',
    'disable_user', 'restore_user', 'update_plugin', 'update_core', 'toggle_rule',
    'kill_switch', 'accept_baseline', 'move_backups_outside_webroot', 'delete_quarantined_user'];
function aegis_approval_create(string $type, array $payload, string $reason, string $risk = 'medium'): ?array {
    if (!in_array($type, AEGIS_ACTION_TYPES, true)) return null;
    $idem = hash('sha256', $type . json_encode($payload));
    $now = aegis_now();
    $row = aegis_locked_json('approvals.json', [], function ($list) use ($type, $payload, $reason, $risk, $idem, $now) {
        if (!is_array($list)) $list = [];
        foreach ($list as $r) {
            if (($r['idem'] ?? '') === $idem && in_array($r['status'] ?? '', ['pending', 'claimed'], true)) {
                return [$list, $r];
            }
        }
        $r = ['id' => 'apr-' . substr($idem, 0, 10) . '-' . substr(hash('sha256', (string) $now), 0, 4),
              'type' => $type, 'payload' => $payload, 'reason' => $reason, 'risk' => $risk,
              'status' => 'pending', 'idem' => $idem, 'created' => aegis_iso($now),
              'expires' => aegis_iso($now + 7 * 86400), 'before' => null, 'after' => null,
              'rollback' => null, 'result' => null];
        $list[] = $r;
        return [array_slice($list, -300), $r];
    });
    aegis_audit('approval.created', ['id' => $row['id'] ?? null, 'type' => $type, 'reason' => $reason]);
    return is_array($row) ? $row : null;
}
function aegis_approvals(): array {
    $list = aegis_read_json('approvals.json', []);
    return is_array($list) ? array_reverse($list) : [];
}
/** Atomic claim: pending -> claimed exactly once; expired approvals cannot run. */
function aegis_approval_claim(string $id, string $by): ?array {
    return aegis_locked_json('approvals.json', [], function ($list) use ($id, $by) {
        if (!is_array($list)) return [[], null];
        foreach ($list as $i => $r) {
            if (($r['id'] ?? '') === $id) {
                if (($r['status'] ?? '') !== 'pending') return [$list, null];
                if (strtotime((string) ($r['expires'] ?? '')) < time()) {
                    $list[$i]['status'] = 'expired';
                    return [$list, null];
                }
                $list[$i]['status'] = 'claimed';
                $list[$i]['claimed_by'] = $by;
                $list[$i]['claimed_at'] = aegis_iso();
                return [$list, $list[$i]];
            }
        }
        return [$list, null];
    });
}
function aegis_approval_finish(string $id, string $status, array $fields): void {
    aegis_locked_json('approvals.json', [], function ($list) use ($id, $status, $fields) {
        if (!is_array($list)) return [[], null];
        foreach ($list as $i => $r) {
            if (($r['id'] ?? '') === $id) {
                $list[$i] = array_merge($r, $fields, ['status' => $status, 'finished_at' => aegis_iso()]);
            }
        }
        return [$list, true];
    });
    aegis_audit('approval.' . $status, ['id' => $id] + $fields);
}

/* ---------------- Real client IP behind Cloudflare ---------------- */
// Cloudflare published IPv4 ranges. CF-Connecting-IP is trusted ONLY when the
// direct peer is inside a Cloudflare range, so the header cannot be spoofed
// by a direct-to-origin attacker. Never block a Cloudflare edge IP itself.
function aegis_cloudflare_ranges(): array {
    return ['173.245.48.0/20','103.21.244.0/22','103.22.200.0/22','103.31.4.0/22',
        '141.101.64.0/18','108.162.192.0/18','190.93.240.0/20','188.114.96.0/20',
        '197.234.240.0/22','198.41.128.0/17','162.158.0.0/15','104.16.0.0/13',
        '104.24.0.0/14','172.64.0.0/13','131.0.72.0/22'];
}
function aegis_ip_in_cidr(string $ip, string $cidr): bool {
    [$net, $bits] = array_pad(explode('/', $cidr), 2, '32');
    $ipL = ip2long($ip); $netL = ip2long($net);
    if ($ipL === false || $netL === false) return false;
    $bits = (int) $bits;
    if ($bits === 0) return true;
    $mask = -1 << (32 - $bits);
    return ($ipL & $mask) === ($netL & $mask);
}
function aegis_is_cloudflare_ip(string $ip): bool {
    foreach (aegis_cloudflare_ranges() as $r) if (aegis_ip_in_cidr($ip, $r)) return true;
    return (bool) preg_match('/^2[0-9a-f]{3}:/i', $ip) && str_starts_with(strtolower($ip), '2606:4700:');
}
function aegis_real_ip(array $server): string {
    $remote = (string) ($server['REMOTE_ADDR'] ?? '');
    $cf = (string) ($server['HTTP_CF_CONNECTING_IP'] ?? '');
    if ($cf !== '' && filter_var($cf, FILTER_VALIDATE_IP) && aegis_is_cloudflare_ip($remote)) return $cf;
    return $remote !== '' ? $remote : 'unknown';
}
function aegis_fingerprint(array $server): string {
    return substr(hash('sha256', ($server['HTTP_USER_AGENT'] ?? '') . '|' .
        ($server['HTTP_ACCEPT_LANGUAGE'] ?? '')), 0, 16);
}

/* ---------------- Rate limiting + IP blocks + login locks ---------------- */
/** Sliding-window counter in a small locked file. Returns [allowed, count, retry_after]. */
function aegis_rate_hit(string $bucket, string $key, int $limit, int $windowSec): array {
    aegis_ensure_state();
    $f = aegis_state_dir() . '/ratelimit/' . preg_replace('/[^a-z0-9_-]/i', '_', $bucket)
       . '-' . substr(hash('sha256', $key), 0, 24) . '.json';
    $lh = fopen($f . '.lock', 'c');
    if ($lh) flock($lh, LOCK_EX);
    try {
        $now = aegis_now();
        $hits = [];
        if (is_readable($f)) {
            $j = json_decode((string) file_get_contents($f), true);
            if (is_array($j)) $hits = array_values(array_filter($j, fn($t) => $now - (int) $t < $windowSec));
        }
        $hits[] = $now;
        if (count($hits) > $limit * 2 + 50) $hits = array_slice($hits, -($limit + 50));
        file_put_contents($f, json_encode($hits));
        $count = count($hits);
        $retry = $count > $limit ? max(1, $windowSec - ($now - (int) $hits[0])) : 0;
        return [$count <= $limit, $count, $retry];
    } finally {
        if ($lh) { flock($lh, LOCK_UN); fclose($lh); }
    }
}
function aegis_ip_blocked(string $ip): ?array {
    $blocks = aegis_read_json('blocks.json', []);
    if (!is_array($blocks)) return null;
    foreach ($blocks as $b) {
        if (($b['ip'] ?? '') === $ip && (int) ($b['until_ts'] ?? 0) > time()) return $b;
    }
    return null;
}
function aegis_block_ip(string $ip, int $minutes, string $reason): array {
    $cfg = aegis_config();
    if (aegis_is_cloudflare_ip($ip)) return ['ok' => false, 'error' => 'Refusing to block a Cloudflare edge IP.'];
    if (in_array($ip, $cfg['allowlist_ips'] ?? [], true)) return ['ok' => false, 'error' => 'IP is allowlisted.'];
    if (!filter_var($ip, FILTER_VALIDATE_IP)) return ['ok' => false, 'error' => 'Invalid IP.'];
    $until = time() + max(1, min($minutes, 7 * 24 * 60)) * 60;
    aegis_locked_json('blocks.json', [], function ($list) use ($ip, $until, $reason) {
        if (!is_array($list)) $list = [];
        $list = array_values(array_filter($list, fn($b) => ($b['ip'] ?? '') !== $ip && (int) ($b['until_ts'] ?? 0) > time()));
        $list[] = ['ip' => $ip, 'until_ts' => $until, 'until' => aegis_iso($until), 'reason' => $reason];
        return [$list, true];
    });
    aegis_audit('ip.blocked', ['ip' => $ip, 'until' => aegis_iso($until), 'reason' => $reason]);
    return ['ok' => true, 'until' => aegis_iso($until)];
}
function aegis_unblock(string $what): array {
    // $what: an IP, an account login/email, or "all". One-tap owner recovery.
    $removed = 0;
    aegis_locked_json('blocks.json', [], function ($list) use ($what, &$removed) {
        if (!is_array($list)) return [[], null];
        $keep = [];
        foreach ($list as $b) {
            if ($what === 'all' || ($b['ip'] ?? '') === $what) { $removed++; continue; }
            $keep[] = $b;
        }
        return [$keep, true];
    });
    aegis_locked_json('locks.json', [], function ($locks) use ($what, &$removed) {
        if (!is_array($locks)) return [[], null];
        foreach (array_keys($locks) as $k) {
            $row = $locks[$k];
            if ($what === 'all' || ($row['ip'] ?? '') === $what
                || strtolower((string) ($row['account'] ?? '')) === strtolower($what)) {
                unset($locks[$k]); $removed++;
            }
        }
        return [$locks, true];
    });
    aegis_audit('unblock', ['what' => $what, 'removed' => $removed]);
    return ['ok' => true, 'removed' => $removed];
}
/**
 * Progressive login lockout keyed by account+IP+fingerprint, plus an
 * IP-aggregate counter for credential stuffing across many accounts.
 * The owner is never locked globally: a lock binds one IP+fingerprint only,
 * caps at 15 minutes for admin accounts, and one-tap unblock clears it.
 */
function aegis_login_lock_check(string $account, string $ip, string $fp): ?array {
    $locks = aegis_read_json('locks.json', []);
    if (!is_array($locks)) return null;
    $now = time();
    foreach (['acct:' . hash('sha256', strtolower($account) . '|' . $ip . '|' . $fp),
              'ip:' . hash('sha256', $ip)] as $k) {
        $row = $locks[$k] ?? null;
        if (is_array($row) && (int) ($row['locked_until_ts'] ?? 0) > $now) {
            return ['retry_after' => (int) $row['locked_until_ts'] - $now,
                    'scope' => str_starts_with($k, 'ip:') ? 'ip' : 'account_ip'];
        }
    }
    return null;
}
function aegis_login_failure(string $account, string $ip, string $fp, bool $isAdminAccount): array {
    $cfg = aegis_config();
    $window = (int) ($cfg['login']['window_minutes'] ?? 30) * 60;
    $acctLimit = (int) ($cfg['login']['account_ip_fails'] ?? 5);
    $ipLimit = (int) ($cfg['login']['ip_fails'] ?? 25);
    $now = time();
    $result = aegis_locked_json('locks.json', [], function ($locks) use ($account, $ip, $fp, $isAdminAccount, $window, $acctLimit, $ipLimit, $now) {
        if (!is_array($locks)) $locks = [];
        // prune stale
        foreach ($locks as $k => $row) {
            if ($now - (int) ($row['updated_ts'] ?? 0) > 86400 && (int) ($row['locked_until_ts'] ?? 0) < $now) unset($locks[$k]);
        }
        $out = ['locked' => false, 'retry_after' => 0, 'fails' => 0, 'ip_fails' => 0];
        $steps = [
            ['key' => 'acct:' . hash('sha256', strtolower($account) . '|' . $ip . '|' . $fp),
             'limit' => $acctLimit, 'field' => 'fails'],
            ['key' => 'ip:' . hash('sha256', $ip), 'limit' => $ipLimit, 'field' => 'ip_fails'],
        ];
        foreach ($steps as $s) {
            $row = $locks[$s['key']] ?? ['fails' => 0, 'first_ts' => $now, 'level' => 0,
                                          'locked_until_ts' => 0, 'account' => $account, 'ip' => $ip];
            if ($now - (int) ($row['first_ts'] ?? $now) > $window && (int) ($row['locked_until_ts'] ?? 0) < $now) {
                $row['fails'] = 0; $row['first_ts'] = $now;
            }
            $row['fails'] = (int) $row['fails'] + 1;
            $row['account'] = $account; $row['ip'] = $ip; $row['updated_ts'] = $now;
            $out[$s['field']] = $row['fails'];
            if ($row['fails'] >= $s['limit']) {
                $row['level'] = (int) ($row['level'] ?? 0) + 1;
                // progressive: 15m, 1h, 6h cap; admin accounts cap at 15m per IP+fp
                $mins = [15, 60, 360][min($row['level'], 3) - 1];
                if ($isAdminAccount) $mins = 15;
                $row['locked_until_ts'] = $now + $mins * 60;
                $row['fails'] = 0; $row['first_ts'] = $now;
                $out['locked'] = true;
                $out['retry_after'] = max($out['retry_after'], $mins * 60);
                $out['scope'] = $s['field'] === 'ip_fails' ? 'ip' : 'account_ip';
            }
            $locks[$s['key']] = $row;
        }
        return [$locks, $out];
    });
    if (!empty($result['locked'])) {
        aegis_incident($isAdminAccount ? 'high' : 'medium', 'login_lockout',
            'Login lockout: ' . $account . ' from ' . $ip,
            'Progressive lockout engaged (' . ($result['scope'] ?? 'account_ip') . ') for '
            . round(($result['retry_after'] ?? 0) / 60) . ' minutes. One-tap unblock in Aegis approvals/incidents.',
            'login-lock:' . strtolower($account) . ':' . $ip,
            ['account' => $account, 'ip' => $ip, 'admin_account' => $isAdminAccount]);
    }
    aegis_audit('login.failure', ['account' => $account, 'ip' => $ip,
        'fails' => $result['fails'] ?? 0, 'ip_fails' => $result['ip_fails'] ?? 0,
        'locked' => !empty($result['locked'])]);
    return is_array($result) ? $result : ['locked' => false];
}
function aegis_login_success(string $account, string $ip, string $fp): void {
    aegis_locked_json('locks.json', [], function ($locks) use ($account, $ip, $fp) {
        if (!is_array($locks)) return [[], null];
        unset($locks['acct:' . hash('sha256', strtolower($account) . '|' . $ip . '|' . $fp)]);
        return [$locks, true];
    });
}

/* ---------------- Registration spam scoring (Dec 29 patterns) ---------------- */
function aegis_gibberish(string $s): array {
    // Returns [is_gibberish, reason]. Conservative: real Nigerian/Canadian
    // names and usernames derived from them must pass.
    $t = strtolower(preg_replace('/[^a-z]/i', '', $s));
    $len = strlen($t);
    if ($len < 6) return [false, ''];
    $vowels = preg_match_all('/[aeiou]/', $t);
    $ratio = $vowels / $len;
    if ($len >= 8 && $vowels === 0) return [true, 'no vowels'];
    if ($len >= 10 && $ratio < 0.12) return [true, 'vowel ratio too low'];
    if (preg_match('/[^aeiou]{6,}/', $t)) return [true, 'long consonant run'];
    // random mixed-case 10-char tokens, e.g. xKqzvLmPwR (Dec 29 pattern)
    if (preg_match('/^[A-Za-z]{10}$/', $s) && preg_match_all('/[A-Z]/', $s) >= 3
        && preg_match_all('/[a-z]/', $s) >= 3 && $ratio < 0.3) {
        return [true, 'random mixed-case 10-char token'];
    }
    return [false, ''];
}
function aegis_spam_score(string $username, string $email, string $first = '', string $last = ''): array {
    $score = 0; $reasons = [];
    $u = strtolower(trim($username)); $e = strtolower(trim($email));
    $name = trim($first . ' ' . $last);
    $coded = ['casino_', 'astrologiy', 'fizicheskaya', 'ohrana', 'seo_', '_seo', 'viagra',
              'porn', 'xxx', 'betting', 'crypto_invest', 'backlink', 'guest_post'];
    foreach ($coded as $c) {
        if (str_contains($u, $c) || str_contains(strtolower($name), $c)) {
            $score += 70; $reasons[] = 'coded spam keyword: ' . $c; break;
        }
    }
    if (preg_match('/^(casino|astrolog|fizicheskaya|ohrana)/', $u)) { $score += 30; $reasons[] = 'coded spam username prefix'; }
    [$g, $why] = aegis_gibberish($username);
    if ($g) { $score += 45; $reasons[] = 'gibberish username (' . $why . ')'; }
    if (preg_match('/^[a-z]{10}$/', $u) && aegis_gibberish($u)[0]) { $score += 25; $reasons[] = '10-char gibberish username'; }
    if (strlen($name) > 40) { $score += 25; $reasons[] = 'overlong generated name'; }
    if ($name !== '' && count(explode(' ', $name)) >= 5) { $score += 20; $reasons[] = 'many-word generated name'; }
    $parts = array_filter(explode(' ', strtolower($name)));
    if (count($parts) >= 2 && count(array_unique($parts)) === 1) { $score += 30; $reasons[] = 'repeated generated name'; }
    if ($first !== '' && aegis_gibberish($first)[0] && aegis_gibberish($last)[0]) {
        $score += 40; $reasons[] = 'gibberish first and last name';
    }
    if (preg_match('/https?:|www\.|\.com|\.ru|\.xyz/i', $name)) { $score += 60; $reasons[] = 'URL in name'; }
    // email signals
    if (preg_match('/^[a-z]@[a-z]\.[a-z]{2,}$/', $e) || in_array($e, ['a@a.com', 'test@test.com', 'admin@admin.com'], true)) {
        $score += 70; $reasons[] = 'junk email address';
    }
    $domain = substr(strrchr($e, '@') ?: '', 1);
    $disposable = ['mailinator.com','tempmail.com','temp-mail.org','10minutemail.com','guerrillamail.com',
        'yopmail.com','throwaway.email','getnada.com','maildrop.cc','sharklasers.com','trashmail.com',
        'fakeinbox.com','dispostable.com','mintemail.com','emailondeck.com','moakt.com','tmpmail.org'];
    if (in_array($domain, $disposable, true)) { $score += 55; $reasons[] = 'disposable email domain'; }
    $local = strstr($e, '@', true) ?: '';
    if (preg_match('/^[a-z]{2,}\d{6,}$/', $local)) { $score += 20; $reasons[] = 'generated email local part'; }
    if ($local !== '' && aegis_gibberish($local)[0] && strlen($local) >= 10) {
        $score += 25; $reasons[] = 'gibberish email local part';
    }
    if (preg_match('/\.(ru|su|top|xyz|click|loan|win)$/', $domain) && $score > 0) {
        $score += 15; $reasons[] = 'high-abuse TLD with other signals';
    }
    return ['score' => min(100, $score), 'reasons' => $reasons];
}

/* ---------------- WAF payload inspection ---------------- */
/**
 * Curated signature set (2026-12-29 expansion). Generic attack classes plus
 * WordPress/plugin virtual-patching patterns for the installed stack
 * (WooCommerce, Stripe, Paystack, LMS, custom sv-* plugins). This is a
 * curated local set, not Wordfence's commercial feed: it covers the common
 * exploit shapes, and the known-good scan + update queue cover the rest.
 * Normalization defeats the usual evasions: repeated URL decoding, HTML
 * entities, null bytes, SQL comment splicing and whitespace tricks.
 */
function aegis_normalize_payload(string $s): string {
    $h = substr($s, 0, 32768);
    for ($i = 0; $i < 3; $i++) {
        $d = urldecode($h);
        if ($d === $h) break;
        $h = $d;
    }
    $h = html_entity_decode($h, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    // JSON-encoded, WP-magic-quoted POST bodies escape quotes (possibly
    // twice); unescape for signature match.
    $h = preg_replace('/\\\\+([\'"])/', '$1', $h);
    $h = str_replace("\0", '', $h);
    $h = strtolower($h);
    // MySQL conditional comments execute their contents: /*!50000UNION*/
    $h = preg_replace('#/\*!\d*\s*(.*?)\*/#s', ' $1 ', $h);
    // SQL comment splicing: union/**/select (comment as space). The
    // comment-removed variant (un/**/ion) is scanned separately below.
    $h = preg_replace('#/\*.*?\*/#s', ' ', $h);
    $h = preg_replace('/[\t\r\n\f\v]+/', ' ', $h);
    $h = preg_replace('/ {2,}/', ' ', $h);
    return $h;
}
function aegis_payload_scan(string $haystack): array {
    $variants = [aegis_normalize_payload($haystack),
                 aegis_normalize_payload(preg_replace('#/\*.*?\*/#s', '', $haystack))];
    // label => regex. Labels are what gets logged, never the raw payload.
    $rules = [
        'sqli' => [
            'union-select' => '/\bunion\s+(all\s+)?select\b/',
            'information-schema' => '/information_schema/',
            'time-based' => '/\b(sleep|benchmark|pg_sleep|waitfor\s+delay)\s*\(/',
            'error-based' => '/\b(extractvalue|updatexml|exp|floor\s*\(\s*rand)\s*\(/',
            'file-read-write' => '/\b(load_file|into\s+(out|dump)file)\b/',
            'xp-cmdshell' => '/xp_cmdshell/',
            'tautology' => '/(\bor\b|\band\b)\s*[\'"]?\d+[\'"]?\s*=\s*[\'"]?\d+/',
            'quoted-tautology' => '/[\'"]\s*(or|and)\s+[\'"][^\'"]*[\'"]\s*=\s*[\'"]/',
            'stacked-query' => '/;\s*(drop|delete|update|insert|alter|truncate)\s+(table|from|into)\b/',
            'group-concat' => '/\bgroup_concat\s*\(/',
            'db-version-probe' => '/(@@version|version\s*\(\s*\)\s*(--|#|\/\*))/',
            'char-concat-obfuscation' => '/\b(char|concat|concat_ws)\s*\(\s*\d+\s*,\s*\d+/',
            'comment-terminator' => '/[\'"]\s*(--|#)\s*$/m',
            'having-probe' => '/\bhaving\s+\d+\s*=\s*\d+/',
        ],
        'xss' => [
            'script-tag' => '/<script[\s>]/',
            'svg-math-handler' => '/<(svg|math)[^>]*\bon\w+\s*=/',
            'img-handler' => '/<img[^>]*\bon(error|load)\s*=/',
            'event-handler' => '/\bon(error|load|mouseover|click|focus|toggle|animationstart)\s*=\s*[\'"]?\s*(alert|prompt|confirm|eval|fetch|document)/',
            'javascript-uri' => '/javascript\s*:/',
            'data-html-uri' => '/data\s*:\s*text\/html/',
            'iframe-srcdoc' => '/<iframe[^>]*(srcdoc|javascript:)/',
            'cookie-access' => '/document\s*\.\s*cookie/',
            'dom-sink' => '/(document\s*\.\s*(write|location)|innerhtml\s*=|eval\s*\()\s*[^)]*(\blocation\b|\bcookie\b|alert\s*\()/',
            'alert-probe' => '/<[^>]+>\s*(alert|prompt|confirm)\s*\(/',
            'body-handler' => '/<body[^>]*\bon\w+\s*=/',
            'form-action-js' => '/<form[^>]*action\s*=\s*[\'"]?\s*javascript:/',
        ],
        'traversal' => [
            'dot-dot' => '#(\.\./|\.\.\\\\)#',
            'etc-passwd' => '#/etc/(passwd|shadow|hosts)\b#',
            'php-wrapper' => '#\b(php|expect|zip|phar|data)://#',
            'file-wrapper' => '#\bfile:///#',
            'proc-self' => '#/proc/self/#',
            'wp-config-probe' => '#wp-config(\.php)?(\.bak|~|\.save|\.old|\.txt)?\b#',
            'env-probe' => '#(^|/|\s)\.env(\.|/|\s|$)#',
            'windows-system' => '#(boot\.ini|win\.ini|c:\\\\windows)#',
            'log-poisoning' => '#(access|error)[._-]log\b.*(\.\./|php://)#',
        ],
        'rce' => [
            'shell-exec' => '/\b(shell_exec|passthru|proc_open|popen)\s*\(/',
            'system-superglobal' => '/\b(system|exec|eval|assert|create_function)\s*\(\s*\$_(get|post|request|cookie|files)/',
            'eval-decode' => '/\beval\s*\(\s*(base64_decode|gzinflate|gzuncompress|str_rot13)\s*\(/',
            'dynamic-superglobal-call' => '/\$_(get|post|request|cookie)\s*\[[^\]]+\]\s*\(/',
            'include-superglobal' => '/\b(include|require)(_once)?\s*\(?\s*\$_(get|post|request|cookie|files)/',
            'preg-replace-e' => '#preg_replace\s*\(\s*[\'"][^\'"]*/e[\'"]#',
            'shell-pipe' => '/(;|\|\||&&|\|)\s*(wget|curl|bash|sh|nc|ncat|python|perl)\b/',
            'backtick-id' => '/`(id|whoami|uname|cat\s)/',
            'command-substitution' => '/\$\(\s*(id|whoami|cat|curl|wget)\b/',
            'upload-move-php' => '/move_uploaded_file\s*\([^)]*\.php/',
        ],
        'xxe' => [
            'doctype-entity' => '/<!doctype[^>]*\[.*<!entity/s',
            'entity-system' => '/<!entity[^>]+system\s+[\'"]/',
            'parameter-entity' => '/<!entity\s+%/',
            'xinclude' => '/<xi:include[^>]+href\s*=/',
        ],
        'deserialization' => [
            'serialized-object' => '/\bo:\d+:"[a-z_\\\\][a-z0-9_\\\\]*":\d+:\{/i',
            'serialized-array-object' => '/\ba:\d+:\{[^}]*o:\d+:"/i',
            'magic-method-probe' => '/__(wakeup|unserialize|destruct|toString|get|set)\s*\(/',
            'unserialize-superglobal' => '/unserialize\s*\(\s*\$_(get|post|request|cookie)/',
            'base64-serialized' => '/\btzo[a-z0-9+\/=]{12,}/', // base64 of O:...
        ],
        'wp_exploit' => [
            'xmlrpc-multicall' => '/system\.multicall/',
            'xmlrpc-pingback' => '/pingback\.(ping|extensions\.getpingbacks)/',
            'xmlrpc-bruteforce-method' => '/(wp|metaweblog|blogger)\.(getusersblogs|getuserblogs|newpost|editpost|deletepost|getposts|getprofile)/',
            'known-exploited-ajax' => '/\b(revslider_ajax_action|showbiz_ajax_action|duplicator_download|wpcf7_ajax|elementor_ajax|updraftplus_ajax|backupbuddy|file_manager|wp_file_manager|connector\.minimal|elfinder)\b/',
            'option-update-probe' => '/\b(update_option|add_option|delete_option)\b[^&]{0,80}\b(admin_email|siteurl|home|users_can_register|default_role|active_plugins)\b/',
            'role-escalation-probe' => '/(role|user_role|wp_capabilities)[^&]{0,40}administrator/',
            'plugin-install-probe' => '#(plugin-install|theme-install|update\.php\?action=(install|upgrade)-plugin)#',
            'rest-user-create-probe' => '#/wp-json/wp/v2/users\b.*(password|roles)#s',
        ],
    ];
    $hits = [];
    foreach ($rules as $rule => $patterns) {
        foreach ($patterns as $label => $p) {
            foreach ($variants as $h) {
                if (preg_match($p, $h)) { $hits[] = ['rule' => $rule, 'pattern' => $label]; break 2; }
            }
        }
    }
    return $hits;
}
/**
 * Virtual patching on the request shape itself, regardless of payload:
 * sensitive-file probes, backup downloads, PHP in uploads, user
 * enumeration, unauthenticated REST writes to users/settings/plugins,
 * plugin/theme editors for non-admins. Returns [rule, label] or null.
 * $loggedIn means any authenticated user; admins are exempted by caller.
 */
function aegis_virtual_patch_check(string $path, string $method, string $query, bool $loggedIn): ?array {
    $p = strtolower(urldecode($path));
    $q = strtolower(urldecode($query));
    $m = strtoupper($method);
    // Sensitive files and backup stores: never served to non-admins.
    if (preg_match('#(^|/)(\.env|\.git/|\.aws/|\.ssh/|wp-config\.php|composer\.(json|lock)|\.htpasswd)#', $p)
        || preg_match('#\.(sql|bak|old|save|swp|log|ini|dist)$#', $p)
        || str_contains($p, '/wp-content/updraft/')
        || str_contains($p, '/wp-content/uploads/sv-backups/')
        || str_contains($p, '/wp-content/backups/')
        || str_contains($p, '/wp-content/ai1wm-backups/')
        || preg_match('#/(phpmyadmin|adminer|pma)/#', $p)
        || str_ends_with($p, '/setup-config.php')) {
        return ['wp_exploit', 'sensitive-file-or-backup-probe'];
    }
    // PHP execution inside uploads is never legitimate.
    if (preg_match('#/wp-content/uploads/.*\.(php\d*|phtml|phar)$#', $p)) {
        return ['wp_exploit', 'php-in-uploads'];
    }
    // User enumeration: author archives and REST user listing, unauthenticated.
    if (!$loggedIn && preg_match('/(^|&)author=\d+/', $q) && !str_contains($p, 'wp-admin')) {
        return ['wp_exploit', 'author-enumeration'];
    }
    if (!$loggedIn && preg_match('#/wp-json/wp/v2/users(/|$)#', $p) && !str_ends_with($p, '/me')) {
        return ['wp_exploit', 'rest-user-enumeration'];
    }
    // Unauthenticated REST writes to account/config surfaces.
    if (!$loggedIn && $m !== 'GET' && $m !== 'HEAD'
        && preg_match('#/wp-json/wp/v2/(users|settings|plugins|themes)(/|$)#', $p)) {
        return ['wp_exploit', 'unauthenticated-rest-write'];
    }
    // Plugin/theme file editors: non-admins never need them.
    if (preg_match('#/wp-admin/(plugin|theme)-editor\.php$#', $p)) {
        return ['wp_exploit', 'file-editor-access'];
    }
    // XML-RPC: method-level checks happen in payload scan; a bare POST with
    // no recognizable safe method is still inspected there.
    return null;
}
function aegis_upload_script_check(string $filename): ?string {
    $f = strtolower(basename($filename));
    if (preg_match('/\.(php\d*|phtml|phar|cgi|pl|asp|aspx|jsp|jspx|shtml|htaccess|html?|js|mjs|exe|sh|bat|cmd|com|scr|vbs|jar|war)$/', $f)) {
        return 'executable/script extension';
    }
    if (preg_match('/\.(php\d*|phtml|phar|html?|js)\.[a-z0-9]{2,5}$/', $f)) return 'double extension hiding script';
    if (str_contains($f, '.htaccess')) return 'htaccess upload';
    return null;
}
/**
 * Paths that must never be WAF-blocked: signature-verified payment
 * webhooks, social-login callbacks, and the standalone agent apps (each
 * with its own auth). Narrowed 2026-12-29: the whole WooCommerce REST
 * namespace is no longer blanket-allowlisted. Only the guest checkout
 * Store API and the webhook endpoints are; wc/v3 order/customer APIs get
 * payload inspection and rate limits like everything else. The full
 * request target (path + query) may be passed so wc-api webhook query
 * strings are recognized.
 */
function aegis_path_allowlisted(string $path): bool {
    $p = strtolower(urldecode($path));
    // Standalone apps with their own auth; file-integrity covered.
    foreach (['/eden/', '/agents/', '/store/', '/mail-app/', '/studio/', '/security/'] as $a) {
        if (str_contains($p, $a)) return true;
    }
    // WooCommerce guest checkout (Store API) must stay open for buyers.
    if (str_contains($p, '/wp-json/wc/store/')) return true;
    // Signature-verified payment webhooks (Paystack/Stripe/WooPayments).
    if (str_contains($p, 'wc-api=') || str_contains($p, '/wc-api/')
        || str_contains($p, '/wp-json/wc-payments/') && str_contains($p, 'webhook')
        || preg_match('#/(paystack|stripe)[^?]*webhook#', $p)) return true;
    // Social login callback (sv-social-auth) and its OAuth return.
    if (str_contains($p, 'sv_social') || str_contains($p, 'sv-social')) return true;
    return false;
}
function aegis_career_action(string $action): bool {
    foreach (['resume', 'interview', 'portfolio', 'linkedin', 'job', 'career', 'eden'] as $a) {
        if (str_contains(strtolower($action), $a)) return true;
    }
    return false;
}

/* ---------------- Plain text + changelog severity ---------------- */
function aegis_plain(string $s): string {
    $s = str_replace(['**', '__', '`'], '', $s);
    $s = preg_replace('/^#{1,6}\s*/m', '', $s);
    $s = preg_replace('/^\s*[-*]\s+/m', '- ', $s);
    $s = str_replace('*', '', $s);
    return trim($s);
}
function aegis_changelog_severity(string $changelog): array {
    $c = strtolower($changelog);
    foreach (['security', 'vulnerab', 'xss', 'sql injection', 'csrf', 'cve-', 'exploit',
              'authentication bypass', 'privilege escalation', 'remote code'] as $k) {
        if (str_contains($c, $k)) {
            return ['severity' => 'high', 'label' => 'security keyword in official changelog: ' . $k,
                    'verified' => true];
        }
    }
    if ($c === '') return ['severity' => 'unknown', 'label' => 'no changelog fetched, unverified', 'verified' => false];
    return ['severity' => 'normal', 'label' => 'no security keyword in changelog, unverified beyond that', 'verified' => false];
}
function aegis_dir_stats(string $path, int $maxFiles = 20000): array {
    if (!is_dir($path)) return ['exists' => false, 'bytes' => 0, 'files' => 0, 'newest' => null];
    $bytes = 0; $files = 0; $newest = 0;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if (!$file->isFile()) continue;
        $bytes += $file->getSize(); $files++;
        $newest = max($newest, $file->getMTime());
        if ($files >= $maxFiles) break;
    }
    return ['exists' => true, 'bytes' => $bytes, 'files' => $files,
            'newest' => $newest ? aegis_iso($newest) : null, 'newest_ts' => $newest];
}

/* ---------------- Critical email alerts (server mail, relevance-gated) ---------------- */
/**
 * One channel Chris actually sees: email, critical incidents only, sent
 * from the server (postmaster@) to the address in live config. Relevance
 * rules mirror the mail policy: critical only, deduped by incident
 * fingerprint, per-kind cooldown, daily cap, plain text, one dashboard
 * link, spam-score check before sending. Every attempt is queued and
 * audited in alert-queue.json whether sent, dry-run or suppressed.
 */
function aegis_alert_spam_check(string $subject, string $body): array {
    $score = 0; $reasons = [];
    $links = preg_match_all('#https?://#i', $body);
    if ($links > 2) { $score += 30; $reasons[] = 'too many links'; }
    if (preg_match('/\b(free money|act now|guaranteed|winner|claim your|limited offer)\b/i', $subject . ' ' . $body)) {
        $score += 40; $reasons[] = 'spam trigger phrase';
    }
    $caps = preg_match_all('/[A-Z]/', $subject);
    if (strlen($subject) > 10 && $caps / max(1, strlen($subject)) > 0.7) {
        $score += 20; $reasons[] = 'shouting subject';
    }
    if (str_contains($body, '<') && str_contains($body, '>')) { $score += 20; $reasons[] = 'html in plain alert'; }
    if (preg_match('/!{3,}/', $subject . $body)) { $score += 15; $reasons[] = 'exclamation spam'; }
    return ['score' => $score, 'reasons' => $reasons, 'ok' => $score < 40];
}
function aegis_alert_queue_record(array $row): void {
    aegis_locked_json('alert-queue.json', [], function ($list) use ($row) {
        if (!is_array($list)) $list = [];
        $list[] = $row;
        return [array_slice($list, -200), true];
    });
    aegis_audit('alert.' . ($row['status'] ?? 'queued'), [
        'incident_id' => $row['incident_id'] ?? null, 'kind' => $row['kind'] ?? null,
        'to_domain' => isset($row['to']) ? substr(strrchr((string) $row['to'], '@') ?: '', 1) : null,
        'spam_score' => $row['spam']['score'] ?? null]);
}
function aegis_alert_critical(array $inc, ?string $toOverride = null, bool $forceDryRun = false, bool $forceSend = false): array {
    $cfg = aegis_config();
    $alerts = $cfg['alerts'] ?? [];
    $to = $toOverride ?? (string) ($alerts['email_to'] ?? '');
    $subject = '[Aegis CRITICAL] ' . substr(preg_replace('/\s+/', ' ', (string) ($inc['title'] ?? 'Security incident')), 0, 90);
    $body = "Aegis, your Skillzversity Security Agent, needs your attention.\n\n"
        . 'What happened: ' . ($inc['title'] ?? '') . "\n"
        . 'Detail: ' . substr((string) ($inc['detail'] ?? ''), 0, 800) . "\n"
        . 'When: ' . ($inc['first_seen'] ?? aegis_iso()) . " UTC\n"
        . 'Incident: ' . ($inc['id'] ?? '') . "\n\n"
        . "Review and act here: https://skillzversity.com/security/\n"
        . "This is a critical-only alert. Routine noise never emails you.\n";
    $spam = aegis_alert_spam_check($subject, $body);
    $row = ['ts' => aegis_iso(), 'incident_id' => $inc['id'] ?? null,
            'kind' => $inc['kind'] ?? null, 'fingerprint' => $inc['fingerprint'] ?? null,
            'to' => $to, 'subject' => $subject, 'spam' => $spam, 'status' => 'queued'];
    if (empty($cfg['features']['email_alerts']) || empty($alerts['email_enabled'])) {
        $row['status'] = 'suppressed_disabled';
    } elseif (!$spam['ok']) {
        $row['status'] = 'suppressed_spam_check';
    } elseif (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        $row['status'] = 'queued_no_recipient';
    } else {
        // Cooldown per kind + daily cap, from the queue itself.
        $queue = (array) aegis_read_json('alert-queue.json', []);
        $cooldown = (int) ($alerts['cooldown_hours'] ?? 6) * 3600;
        $sentToday = 0;
        foreach ($queue as $q) {
            if (($q['status'] ?? '') !== 'sent') continue;
            $ts = strtotime((string) ($q['ts'] ?? '')) ?: 0;
            if (time() - $ts < 86400) $sentToday++;
            if (($q['kind'] ?? '') === ($inc['kind'] ?? '') && time() - $ts < $cooldown
                && ($q['fingerprint'] ?? '') !== ($inc['fingerprint'] ?? '')) {
                $row['status'] = 'suppressed_cooldown';
            }
            if (($q['fingerprint'] ?? '') === ($inc['fingerprint'] ?? '') && ($inc['fingerprint'] ?? '') !== '') {
                $row['status'] = 'suppressed_duplicate';
            }
        }
        if ($row['status'] === 'queued' && $sentToday >= (int) ($alerts['max_per_day'] ?? 5)) {
            $row['status'] = 'suppressed_daily_cap';
        }
        if ($row['status'] === 'queued') {
            if ($forceDryRun || (!$forceSend && !empty($alerts['dry_run']))) {
                $row['status'] = 'dry_run';
            } else {
                $from = (string) ($alerts['from'] ?? 'postmaster@skillzversity.com');
                $headers = 'From: Aegis Security <' . $from . ">\r\n"
                    . 'Reply-To: ' . $from . "\r\n"
                    . "Content-Type: text/plain; charset=UTF-8\r\n"
                    . 'X-Aegis-Incident: ' . ($inc['id'] ?? '') . "\r\n";
                $sent = @mail($to, $subject, $body, $headers, '-f' . $from);
                $row['status'] = $sent ? 'sent' : 'send_failed';
            }
        }
    }
    aegis_alert_queue_record($row);
    return $row;
}

/* ---------------- Two-factor authentication (TOTP) ---------------- */
/**
 * RFC 6238 TOTP for admin accounts. Secrets are AES-256-GCM encrypted with
 * a key file outside the webroot (state dir, 0600, generated server-side,
 * never in this repo). Recovery codes are stored only as SHA-256 hashes
 * and consumed on use. Enrollment is per-admin and opt-in until Chris
 * turns on enforcement; nobody is locked out by this code existing.
 */
function aegis_totp_key(): string {
    aegis_ensure_state();
    $f = aegis_state_dir() . '/.aegis-key';
    if (is_readable($f)) {
        $k = base64_decode(trim((string) file_get_contents($f)), true);
        if (is_string($k) && strlen($k) === 32) return $k;
    }
    $k = random_bytes(32);
    file_put_contents($f, base64_encode($k));
    @chmod($f, 0600);
    return $k;
}
function aegis_secret_encrypt(string $plain): string {
    $iv = random_bytes(12); $tag = '';
    $ct = openssl_encrypt($plain, 'aes-256-gcm', aegis_totp_key(), OPENSSL_RAW_DATA, $iv, $tag);
    return base64_encode($iv . $tag . $ct);
}
function aegis_secret_decrypt(string $enc): ?string {
    $raw = base64_decode($enc, true);
    if (!is_string($raw) || strlen($raw) < 29) return null;
    $iv = substr($raw, 0, 12); $tag = substr($raw, 12, 16); $ct = substr($raw, 28);
    $pt = openssl_decrypt($ct, 'aes-256-gcm', aegis_totp_key(), OPENSSL_RAW_DATA, $iv, $tag);
    return $pt === false ? null : $pt;
}
function aegis_base32_encode(string $bin): string {
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $out = ''; $buffer = 0; $bits = 0;
    foreach (str_split($bin) as $ch) {
        $buffer = ($buffer << 8) | ord($ch); $bits += 8;
        while ($bits >= 5) { $bits -= 5; $out .= $alphabet[($buffer >> $bits) & 31]; }
    }
    if ($bits > 0) $out .= $alphabet[($buffer << (5 - $bits)) & 31];
    return $out;
}
function aegis_base32_decode(string $s): ?string {
    $s = strtoupper(preg_replace('/[^A-Z2-7]/', '', $s));
    $map = array_flip(str_split('ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'));
    $out = ''; $buffer = 0; $bits = 0;
    foreach (str_split($s) as $ch) {
        if (!isset($map[$ch])) return null;
        $buffer = ($buffer << 5) | $map[$ch]; $bits += 5;
        if ($bits >= 8) { $bits -= 8; $out .= chr(($buffer >> $bits) & 255); }
    }
    return $out;
}
function aegis_totp_new_secret(): string { return aegis_base32_encode(random_bytes(20)); }
function aegis_totp_code(string $secretB32, ?int $ts = null): ?string {
    $key = aegis_base32_decode($secretB32);
    if ($key === null || $key === '') return null;
    $counter = intdiv($ts ?? time(), 30);
    $bin = pack('N*', 0) . pack('N*', $counter);
    $hash = hash_hmac('sha1', $bin, $key, true);
    $offset = ord($hash[19]) & 0x0f;
    $code = ((ord($hash[$offset]) & 0x7f) << 24) | (ord($hash[$offset + 1]) << 16)
          | (ord($hash[$offset + 2]) << 8) | ord($hash[$offset + 3]);
    return str_pad((string) ($code % 1000000), 6, '0', STR_PAD_LEFT);
}
/** Returns the matched timestep or null. Window +-1 step for clock drift. */
function aegis_totp_verify(string $secretB32, string $code, ?int $ts = null): ?int {
    $code = preg_replace('/\D/', '', $code);
    if (strlen($code) !== 6) return null;
    $now = $ts ?? time();
    foreach ([-30, 0, 30] as $drift) {
        $expected = aegis_totp_code($secretB32, $now + $drift);
        if ($expected !== null && hash_equals($expected, $code)) return intdiv($now + $drift, 30);
    }
    return null;
}
function aegis_recovery_codes_new(int $n = 10): array {
    $codes = [];
    for ($i = 0; $i < $n; $i++) {
        $raw = strtoupper(bin2hex(random_bytes(6))); // 12 hex chars
        $codes[] = substr($raw, 0, 4) . '-' . substr($raw, 4, 4) . '-' . substr($raw, 8, 4);
    }
    return $codes;
}
function aegis_totp_store(): array {
    $s = aegis_read_json('twofactor.json', []);
    return is_array($s) ? $s : [];
}
function aegis_totp_status(int $userId): array {
    $row = aegis_totp_store()[(string) $userId] ?? null;
    if (!is_array($row)) return ['enrolled' => false, 'pending' => false];
    return ['enrolled' => !empty($row['enabled']), 'pending' => !empty($row['pending_secret_enc']),
            'enrolled_at' => $row['enrolled_at'] ?? null,
            'recovery_left' => count($row['recovery_hashes'] ?? [])];
}
function aegis_totp_enroll_start(int $userId, string $accountLabel): array {
    $secret = aegis_totp_new_secret();
    aegis_locked_json('twofactor.json', [], function ($store) use ($userId, $secret) {
        if (!is_array($store)) $store = [];
        $row = $store[(string) $userId] ?? [];
        $row['pending_secret_enc'] = aegis_secret_encrypt($secret);
        $row['pending_ts'] = time();
        $store[(string) $userId] = $row;
        return [$store, true];
    });
    aegis_audit('totp.enroll_started', ['user_id' => $userId]);
    $label = rawurlencode('Skillzversity:' . $accountLabel);
    return ['secret' => $secret,
            'otpauth_uri' => 'otpauth://totp/' . $label . '?secret=' . $secret
                . '&issuer=Skillzversity&algorithm=SHA1&digits=6&period=30'];
}
function aegis_totp_enroll_confirm(int $userId, string $code): array {
    $result = aegis_locked_json('twofactor.json', [], function ($store) use ($userId, $code) {
        if (!is_array($store)) return [[], ['ok' => false, 'error' => 'no_pending_enrollment']];
        $row = $store[(string) $userId] ?? null;
        if (!is_array($row) || empty($row['pending_secret_enc'])) {
            return [$store, ['ok' => false, 'error' => 'no_pending_enrollment']];
        }
        if (time() - (int) ($row['pending_ts'] ?? 0) > 900) {
            return [$store, ['ok' => false, 'error' => 'enrollment_expired']];
        }
        $secret = aegis_secret_decrypt((string) $row['pending_secret_enc']);
        if ($secret === null || aegis_totp_verify($secret, $code) === null) {
            return [$store, ['ok' => false, 'error' => 'bad_code']];
        }
        $recovery = aegis_recovery_codes_new(10);
        $row['secret_enc'] = $row['pending_secret_enc'];
        unset($row['pending_secret_enc'], $row['pending_ts']);
        $row['enabled'] = true;
        $row['enrolled_at'] = aegis_iso();
        $row['recovery_hashes'] = array_map(fn($c) => hash('sha256', strtoupper(str_replace('-', '', $c))), $recovery);
        $row['last_step'] = intdiv(time(), 30);
        $store[(string) $userId] = $row;
        return [$store, ['ok' => true, 'recovery_codes' => $recovery]];
    });
    if (!empty($result['ok'])) aegis_audit('totp.enrolled', ['user_id' => $userId]);
    return is_array($result) ? $result : ['ok' => false, 'error' => 'failed'];
}
/**
 * Verify a login code: TOTP (with replay protection) or a recovery code
 * (consumed). Returns ['ok'=>bool,'method'=>'totp'|'recovery'|null].
 */
function aegis_totp_login_verify(int $userId, string $code): array {
    $code = trim($code);
    if ($code === '') return ['ok' => false, 'method' => null, 'error' => 'code_required'];
    return aegis_locked_json('twofactor.json', [], function ($store) use ($userId, $code) {
        if (!is_array($store)) return [[], ['ok' => false, 'method' => null]];
        $row = $store[(string) $userId] ?? null;
        if (!is_array($row) || empty($row['enabled']) || empty($row['secret_enc'])) {
            return [$store, ['ok' => false, 'method' => null, 'error' => 'not_enrolled']];
        }
        $secret = aegis_secret_decrypt((string) $row['secret_enc']);
        if ($secret !== null) {
            $step = aegis_totp_verify($secret, $code);
            if ($step !== null) {
                if ($step < (int) ($row['last_step'] ?? 0)
                    || ($step === (int) ($row['last_step'] ?? 0) && !empty($row['step_used']))) {
                    return [$store, ['ok' => false, 'method' => null, 'error' => 'code_replayed']];
                }
                $row['last_step'] = $step; $row['step_used'] = true;
                $store[(string) $userId] = $row;
                return [$store, ['ok' => true, 'method' => 'totp']];
            }
        }
        $hash = hash('sha256', strtoupper(str_replace(['-', ' '], '', $code)));
        foreach (($row['recovery_hashes'] ?? []) as $i => $h) {
            if (hash_equals((string) $h, $hash)) {
                unset($row['recovery_hashes'][$i]);
                $row['recovery_hashes'] = array_values($row['recovery_hashes']);
                $store[(string) $userId] = $row;
                return [$store, ['ok' => true, 'method' => 'recovery',
                                  'recovery_left' => count($row['recovery_hashes'])]];
            }
        }
        return [$store, ['ok' => false, 'method' => null, 'error' => 'bad_code']];
    });
}
function aegis_totp_disable(int $userId, string $code): array {
    $v = aegis_totp_login_verify($userId, $code);
    if (empty($v['ok'])) return ['ok' => false, 'error' => $v['error'] ?? 'bad_code'];
    aegis_locked_json('twofactor.json', [], function ($store) use ($userId) {
        if (is_array($store)) unset($store[(string) $userId]);
        return [$store, true];
    });
    aegis_audit('totp.disabled', ['user_id' => $userId]);
    return ['ok' => true];
}
function aegis_totp_reset_user(int $userId, string $by): void {
    aegis_locked_json('twofactor.json', [], function ($store) use ($userId) {
        if (is_array($store)) unset($store[(string) $userId]);
        return [$store, true];
    });
    aegis_audit('totp.reset_by_owner', ['user_id' => $userId, 'by' => $by]);
}

/* ---------------- Malware heuristics (known-good scan companion) ---------------- */
/**
 * High-confidence PHP malware shapes. Returns findings with severity:
 * critical = webshell/backdoor shape, review = suspicious but seen in
 * legitimate libraries. The scanner excludes Wordfence's own signature
 * files and Aegis itself, which legitimately contain these strings.
 */
function aegis_malware_scan_content(string $content, string $path = ''): array {
    $c = substr($content, 0, 1048576);
    $findings = [];
    $critical = [
        'eval-decoded-payload' => '/\beval\s*\(\s*(base64_decode|gzinflate|gzuncompress|str_rot13|rawurldecode)\s*\(/i',
        'assert-superglobal' => '/\bassert\s*\(\s*\$_(get|post|request|cookie)/i',
        'eval-superglobal' => '/\beval\s*\(\s*\$_(get|post|request|cookie|files)/i',
        'dynamic-superglobal-call' => '/\$_(get|post|request|cookie)\s*\[[^\]]{1,40}\]\s*\(/i',
        'shell-superglobal' => '/\b(shell_exec|passthru|system|exec|proc_open|popen)\s*\(\s*\$_(get|post|request|cookie)/i',
        'include-superglobal' => '/(^|[;{}]|\?>)\s*(include|require)(_once)?\s*\(?\s*\$_(get|post|request|cookie|files)/im',
        'preg-replace-eval' => '#preg_replace\s*\(\s*[\'"][^\'"]*/e[\'"]#i',
        'known-webshell-name' => '/\b(c99shell|r57shell|wso\s*shell|filesman|b374k|indoxploit|alfa\s*shell|mini\s*shell)\b/i',
        'upload-to-php' => '/move_uploaded_file\s*\([^;]{0,200}\.php/i',
        'write-php-from-request' => '/file_put_contents\s*\([^;]{0,200}\.php[^;]{0,200}\$_(get|post|request)/is',
        'hidden-eval-blob' => '/\beval\s*\(\s*[\'"][a-z0-9+\/=]{200,}[\'"]\s*\)/i',
    ];
    foreach ($critical as $label => $p) {
        if (preg_match($p, $c)) $findings[] = ['severity' => 'critical', 'pattern' => $label, 'path' => $path];
    }
    $review = [
        'create-function' => '/\bcreate_function\s*\(/i',
        'base64-long-blob' => '/[\'"][a-z0-9+\/]{500,}={0,2}[\'"]/i',
        'obfuscated-variable-functions' => '/\$\{\s*[\'"][a-z0-9_]+[\'"]\s*\}\s*\(/i',
        'crypto-miner-string' => '/(coinhive|cryptonight|stratum\+tcp|xmrig)/i',
        'hidden-iframe-injection' => '/<iframe[^>]+(width|height)\s*=\s*[\'"]?0/i',
    ];
    foreach ($review as $label => $p) {
        if (preg_match($p, $c)) $findings[] = ['severity' => 'review', 'pattern' => $label, 'path' => $path];
    }
    return $findings;
}
