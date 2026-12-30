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
            'rate_limit' => 'block',
        ],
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
    return is_array($inc) ? $inc : [];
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
function aegis_payload_scan(string $haystack): array {
    $h = strtolower(substr($haystack, 0, 16384));
    $h = urldecode($h);
    $rules = [
        'sqli' => ['union select', 'union all select', 'information_schema', 'sleep(',
                   'benchmark(', 'xp_cmdshell', "' or '1'='1", '" or "1"="1',
                   ' or 1=1--', 'extractvalue(', 'updatexml(', 'load_file('],
        'xss' => ['<script', 'javascript:', 'onerror=', 'onload=', '<svg', '<iframe',
                  'document.cookie', '"><script', "'><script"],
        'traversal' => ['../', '..\\', '/etc/passwd', 'php://filter', 'php://input',
                        'data://text', 'expect://', '/proc/self'],
        'rce' => ['shell_exec', 'passthru(', 'system($_', 'eval($_', 'base64_decode($_',
                  'assert($_', 'preg_replace(/e', ';wget ', ';curl ', '|bash', '`id`'],
    ];
    $hits = [];
    foreach ($rules as $rule => $patterns) {
        foreach ($patterns as $p) {
            if (str_contains($h, $p)) { $hits[] = ['rule' => $rule, 'pattern' => $p]; break; }
        }
    }
    return $hits;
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
/** Paths that must never be WAF-blocked: payment webhooks, social callbacks, agents. */
function aegis_path_allowlisted(string $path): bool {
    $p = strtolower($path);
    foreach (['wc-api', '/wp-json/wc/', 'paystack', 'stripe', 'webhook', 'sv_social',
              'oauth', '/eden/', '/agents/', '/store/', '/mail-app/', '/studio/',
              '/security/', 'atlas', 'callback'] as $a) {
        if (str_contains($p, $a)) return true;
    }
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
