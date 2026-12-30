<?php
/**
 * Plugin Name: Skillzversity Aegis (mu-plugin active protection)
 * Description: Aegis Security Agent early-load guard: login lockout, registration
 *              spam rejection/quarantine, WAF payload blocking, endpoint rate
 *              limits, upload script blocking, config-drift watch. State lives
 *              outside the webroot in /home/elajremo/security-agent/. Kill
 *              switch and per-rule log/block modes in the /security/ dashboard.
 * Version: 1.0.0
 * Author: Skillzversity
 */
declare(strict_types=1);
defined('ABSPATH') || exit;

$aegisLib = '/home/elajremo/security-agent/lib/aegis-lib.php';
if (!is_readable($aegisLib)) { error_log('Aegis: core library missing, guard inert'); return; }
require_once $aegisLib;

final class SV_Aegis_Guard {
    private static ?array $cfg = null;
    public static function cfg(): array {
        if (self::$cfg === null) self::$cfg = aegis_config();
        return self::$cfg;
    }
    public static function mode(): string { return (string) (self::cfg()['mode'] ?? 'active'); }
    public static function ruleMode(string $rule): string {
        if (self::mode() === 'off') return 'off';
        if (self::mode() === 'paused') return 'log';
        return (string) (self::cfg()['rules'][$rule] ?? 'block');
    }
    public static function ip(): string { return aegis_real_ip($_SERVER); }
    public static function path(): string {
        return (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    }
    public static function isAdmin(): bool {
        return function_exists('is_user_logged_in') && is_user_logged_in()
            && function_exists('current_user_can') && current_user_can('manage_options');
    }
    public static function allowlistedIp(): bool {
        return in_array(self::ip(), self::cfg()['allowlist_ips'] ?? [], true);
    }

    public static function boot(): void {
        if (self::mode() === 'off') return;
        self::selfIntegrity();
        add_action('init', [self::class, 'inspectRequest'], 1);
        add_filter('authenticate', [self::class, 'checkLoginLock'], 4, 3);
        add_action('wp_login_failed', [self::class, 'onLoginFailed']);
        add_action('wp_login', [self::class, 'onLoginSuccess'], 10, 2);
        add_filter('registration_errors', [self::class, 'registrationGuard'], 5, 3);
        add_filter('woocommerce_registration_errors', [self::class, 'wooRegistrationGuard'], 5, 3);
        add_action('register_form', [self::class, 'registerHoneypot']);
        add_action('user_register', [self::class, 'onUserRegister'], 5);
        add_filter('wp_handle_upload_prefilter', [self::class, 'uploadPrefilter']);
        add_filter('upload_mimes', [self::class, 'uploadMimes']);
        add_action('set_user_role', [self::class, 'onRoleChange'], 10, 3);
        add_action('add_user_role', [self::class, 'onRoleChange'], 10, 2);
        add_action('activated_plugin', [self::class, 'onPluginToggle']);
        add_action('deactivated_plugin', [self::class, 'onPluginToggle']);
        add_action('update_option', [self::class, 'onOptionUpdate'], 10, 3);
    }

    private static function selfIntegrity(): void {
        // Cheap: one hash of this small file per request is avoided; check at
        // most hourly via a state timestamp, plus on admin requests.
        $state = aegis_read_json('self-integrity.json', []);
        $last = (int) ($state['checked_ts'] ?? 0);
        if (time() - $last < 3600 && !str_contains(self::path(), '/wp-admin')) return;
        $hash = hash_file('sha256', __FILE__);
        $libHash = hash_file('sha256', '/home/elajremo/security-agent/lib/aegis-lib.php');
        $known = $state['mu_hash'] ?? null;
        if ($known !== null && !hash_equals((string) $known, (string) $hash)) {
            aegis_incident('critical', 'self_integrity', 'Aegis guard file changed',
                'The mu-plugin guard hash differs from the recorded baseline. If this was not a '
                . 'planned deploy, treat as compromise. Guard keeps running for availability.',
                'self-integrity-mu', ['old' => $known, 'new' => $hash]);
        }
        aegis_write_json('self-integrity.json', ['checked_ts' => time(),
            'mu_hash' => $known ?? $hash, 'lib_hash' => $state['lib_hash'] ?? $libHash,
            'pending_mu_hash' => $hash, 'pending_lib_hash' => $libHash]);
    }

    private static function block(string $rule, string $why, int $code = 403): void {
        $mode = self::ruleMode($rule);
        aegis_audit('waf.' . ($mode === 'block' ? 'blocked' : 'logged'),
            ['rule' => $rule, 'why' => $why, 'ip' => self::ip(), 'path' => self::path()]);
        aegis_incident($mode === 'block' ? 'medium' : 'low', 'waf_' . $rule,
            ($mode === 'block' ? 'Blocked ' : 'Logged ') . $rule . ' attempt',
            $why . ' Path ' . self::path() . ' from ' . self::ip() . '.',
            'waf:' . $rule . ':' . self::ip() . ':' . self::path(),
            ['ip' => self::ip(), 'path' => self::path()]);
        if ($mode !== 'block') return;
        status_header($code);
        header('X-Aegis: blocked-' . $rule);
        header('Content-Type: text/plain; charset=utf-8');
        echo "Request blocked by Skillzversity security. If you are a student and this is a mistake, contact support.\n";
        exit;
    }

    public static function inspectRequest(): void {
        $cfg = self::cfg();
        if (empty($cfg['features']['waf'])) return;
        $path = self::path();
        $method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $ip = self::ip();

        // Temporary IP blocks (approval-created), never Cloudflare edges.
        if (!self::allowlistedIp() && !aegis_path_allowlisted($path)) {
            $b = aegis_ip_blocked($ip);
            if ($b) self::block('rate_limit', 'Temporarily blocked IP: ' . ($b['reason'] ?? ''));
        }
        if (self::isAdmin() || self::allowlistedIp()) return;
        if (aegis_path_allowlisted($path)) return; // webhooks, callbacks, agents: never block

        $isAjax = str_ends_with($path, '/admin-ajax.php');
        $isRest = str_contains($path, '/wp-json/');
        $isLogin = str_ends_with($path, '/wp-login.php') || str_contains($path, 'sv-login');
        $isRegisterPost = $method === 'POST' && (str_contains($path, '/register')
            || (isset($_POST['action']) && str_contains((string) $_POST['action'], 'register')));
        $isCheckout = $method === 'POST' && str_contains($path, 'checkout');
        $sensitive = $isAjax || $isRest || $isLogin || $isRegisterPost || $isCheckout
            || str_contains($path, '/wp-admin/');

        // Upload script check on any request carrying files.
        if (!empty($_FILES) && !empty($cfg['features']['upload_guard'])) {
            foreach ($_FILES as $f) {
                $names = is_array($f['name'] ?? null) ? $f['name'] : [$f['name'] ?? ''];
                foreach ($names as $n) {
                    $bad = aegis_upload_script_check((string) $n);
                    if ($bad) self::block('upload_script', 'Script upload attempted: ' . basename((string) $n) . ' (' . $bad . ')');
                }
            }
        }
        if (!$sensitive) return;

        // Payload inspection, bounded. Career-tool guest actions are log-only:
        // students legitimately paste code and resume text there.
        $action = isset($_REQUEST['action']) ? sanitize_key((string) wp_unslash($_REQUEST['action'])) : '';
        $career = $isAjax && aegis_career_action($action);
        $blob = $path . '?' . substr((string) ($_SERVER['QUERY_STRING'] ?? ''), 0, 4096);
        if ($method === 'POST' && !$isLogin) {
            $blob .= ' ' . substr(json_encode(array_slice($_POST, 0, 40)) ?: '', 0, 8192);
        }
        $hits = aegis_payload_scan($blob);
        foreach ($hits as $hit) {
            if ($career) {
                aegis_audit('waf.logged', ['rule' => $hit['rule'], 'why' => 'career-tool allowlist log-only',
                    'pattern' => $hit['pattern'], 'ip' => $ip, 'action' => $action]);
                continue;
            }
            self::block($hit['rule'], 'Malicious payload pattern: ' . $hit['pattern']);
        }

        // Rate limits for unauthenticated sensitive endpoints.
        if (is_user_logged_in()) return;
        $rate = $cfg['rate'] ?? [];
        $checks = [];
        if ($isAjax) $checks[] = ['ajax', $career ? (int) ($rate['ajax_career_per_min'] ?? 300)
                                                  : (int) ($rate['ajax_per_min'] ?? 120), 60];
        if ($isRest) $checks[] = ['rest', (int) ($rate['rest_per_min'] ?? 180), 60];
        if ($isLogin && $method === 'POST') $checks[] = ['login', (int) ($rate['login_post_per_min'] ?? 20), 60];
        if ($isRegisterPost) $checks[] = ['register', (int) ($rate['register_per_hour'] ?? 10), 3600];
        if ($isCheckout) $checks[] = ['checkout', (int) ($rate['checkout_post_per_min'] ?? 30), 60];
        foreach ($checks as [$bucket, $limit, $window]) {
            [$allowed, $count, $retry] = aegis_rate_hit($bucket, $ip, $limit, $window);
            if (!$allowed) {
                header('Retry-After: ' . $retry);
                self::block('rate_limit', "Rate limit {$bucket}: {$count} requests in window from {$ip}", 429);
            }
        }
    }

    /* ---------------- Login guard ---------------- */
    public static function checkLoginLock($user, $username, $password) {
        $cfg = self::cfg();
        if (empty($cfg['features']['login_guard']) || self::ruleMode('login_lockout') === 'off') return $user;
        if (!$username || self::allowlistedIp()) return $user;
        $lock = aegis_login_lock_check((string) $username, self::ip(), aegis_fingerprint($_SERVER));
        if ($lock && self::ruleMode('login_lockout') === 'block') {
            $mins = max(1, (int) ceil($lock['retry_after'] / 60));
            return new WP_Error('aegis_locked',
                "Too many failed attempts. Try again in about {$mins} minute(s), or use password reset.");
        }
        return $user;
    }
    public static function onLoginFailed(string $username): void {
        $cfg = self::cfg();
        if (empty($cfg['features']['login_guard']) || self::allowlistedIp()) return;
        $target = get_user_by('login', $username) ?: get_user_by('email', $username);
        $isAdmin = $target && user_can($target, 'manage_options');
        aegis_login_failure($username, self::ip(), aegis_fingerprint($_SERVER), (bool) $isAdmin);
    }
    public static function onLoginSuccess(string $username, $user): void {
        aegis_login_success($username, self::ip(), aegis_fingerprint($_SERVER));
        if ($user && user_can($user, 'manage_options')) {
            aegis_audit('login.admin_success', ['account' => $username, 'ip' => self::ip()]);
        }
    }

    /* ---------------- Registration guard ---------------- */
    public static function registerHoneypot(): void {
        echo '<p style="display:none"><label>Leave empty<input type="text" name="aegis_hp" value="" autocomplete="off" tabindex="-1"></label></p>';
        echo '<input type="hidden" name="aegis_ts" value="' . esc_attr((string) time()) . '">';
    }
    private static function spamVerdict(string $username, string $email): array {
        $first = isset($_POST['first_name']) ? sanitize_text_field((string) wp_unslash($_POST['first_name'])) : '';
        $last = isset($_POST['last_name']) ? sanitize_text_field((string) wp_unslash($_POST['last_name'])) : '';
        $v = aegis_spam_score($username, $email, $first, $last);
        if (!empty($_POST['aegis_hp'])) { $v['score'] = 100; $v['reasons'][] = 'honeypot filled'; }
        if (isset($_POST['aegis_ts']) && time() - (int) $_POST['aegis_ts'] < 3) {
            $v['score'] = min(100, $v['score'] + 40); $v['reasons'][] = 'submitted too fast';
        }
        return $v;
    }
    public static function registrationGuard($errors, $username, $email) {
        $cfg = self::cfg();
        if (empty($cfg['features']['registration_guard'])) return $errors;
        $v = self::spamVerdict((string) $username, (string) $email);
        $rejectAt = (int) ($cfg['spam']['reject_at'] ?? 70);
        if ($v['score'] >= $rejectAt && self::ruleMode('spam_registration') === 'block') {
            aegis_incident('medium', 'spam_registration', 'Spam registration rejected',
                'Score ' . $v['score'] . ': ' . implode('; ', $v['reasons'])
                . ' Username ' . $username . ' from ' . self::ip() . '.',
                'spam-reg:' . strtolower((string) $username) . ':' . self::ip(),
                ['score' => $v['score'], 'reasons' => $v['reasons'], 'ip' => self::ip()]);
            $errors->add('aegis_spam', 'We could not create that account. Please use your real name and a permanent email address, or contact support.');
        } elseif ($v['score'] >= (int) ($cfg['spam']['quarantine_at'] ?? 45)) {
            // Mid-score: account may be created, then quarantined in user_register.
            $GLOBALS['aegis_spam_verdict'] = $v;
        }
        return $errors;
    }
    public static function wooRegistrationGuard($errors, $username, $email) {
        return self::registrationGuard($errors, $username, $email);
    }
    public static function onUserRegister(int $userId): void {
        $user = get_userdata($userId);
        if (!$user) return;
        if (in_array('administrator', (array) $user->roles, true)) {
            aegis_incident('critical', 'admin_created', 'New administrator account created',
                'User ' . $user->user_login . ' (ID ' . $userId . ') was created with administrator role from '
                . self::ip() . '. If Chris did not do this, disable it in Aegis approvals.',
                'admin-created:' . $userId, ['user_id' => $userId, 'ip' => self::ip()]);
            aegis_approval_create('disable_user', ['user_id' => $userId],
                'New administrator created; disable if not Chris-approved.', 'high');
            return;
        }
        $v = $GLOBALS['aegis_spam_verdict'] ?? null;
        if (!$v) {
            $v = aegis_spam_score($user->user_login, $user->user_email,
                (string) $user->first_name, (string) $user->last_name);
        }
        $cfg = self::cfg();
        if (($v['score'] ?? 0) >= (int) ($cfg['spam']['quarantine_at'] ?? 45)
            && self::ruleMode('spam_registration') === 'block') {
            $prior = (array) $user->roles;
            $user->set_role('');
            update_user_meta($userId, 'aegis_quarantined', ['score' => $v['score'],
                'reasons' => $v['reasons'], 'prior_roles' => $prior, 'ts' => aegis_iso()]);
            aegis_incident('medium', 'spam_quarantine', 'Registration quarantined',
                'User ' . $user->user_login . ' score ' . $v['score'] . ': '
                . implode('; ', $v['reasons']) . '. Role removed, reversible in approvals.',
                'spam-quarantine:' . $userId, ['user_id' => $userId, 'score' => $v['score']]);
            aegis_approval_create('restore_user', ['user_id' => $userId],
                'Restore quarantined registration if it is a real student.', 'low');
            aegis_approval_create('delete_quarantined_user', ['user_id' => $userId],
                'Delete quarantined spam registration after review.', 'medium');
        }
    }

    /* ---------------- Upload guard ---------------- */
    public static function uploadPrefilter(array $file): array {
        $bad = aegis_upload_script_check((string) ($file['name'] ?? ''));
        if ($bad && self::ruleMode('upload_script') === 'block') {
            $file['error'] = 'This file type is not allowed for security reasons.';
            aegis_incident('high', 'upload_script', 'Script upload blocked',
                basename((string) $file['name']) . ' (' . $bad . ') from ' . self::ip() . '.',
                'upload:' . self::ip() . ':' . basename((string) $file['name']),
                ['ip' => self::ip()]);
        }
        return $file;
    }
    public static function uploadMimes(array $mimes): array {
        foreach (['php', 'phtml', 'phar', 'html', 'htm', 'js', 'exe', 'sh'] as $ext) unset($mimes[$ext]);
        return $mimes;
    }

    /* ---------------- Drift watch ---------------- */
    public static function onRoleChange(int $userId, string $role, $oldRoles = []): void {
        if ($role === 'administrator') {
            $user = get_userdata($userId);
            aegis_incident('critical', 'role_escalation', 'User promoted to administrator',
                'User ' . ($user ? $user->user_login : $userId) . ' gained administrator role. Actor IP '
                . self::ip() . '. If not Chris-approved, disable in approvals.',
                'role-esc:' . $userId . ':' . date('YmdH'), ['user_id' => $userId, 'ip' => self::ip()]);
            aegis_approval_create('disable_user', ['user_id' => $userId],
                'Promoted to administrator; disable if not Chris-approved.', 'high');
        }
        aegis_audit('user.role_change', ['user_id' => $userId, 'role' => $role, 'ip' => self::ip()]);
    }
    public static function onPluginToggle(string $plugin): void {
        $action = current_action();
        aegis_incident('medium', 'plugin_toggle', 'Plugin ' . ($action === 'activated_plugin' ? 'activated' : 'deactivated'),
            $plugin . ' by ' . (is_user_logged_in() ? wp_get_current_user()->user_login : 'unknown')
            . ' from ' . self::ip() . '.',
            'plugin-toggle:' . $plugin . ':' . $action . ':' . date('YmdH'),
            ['plugin' => $plugin, 'action' => $action]);
        aegis_audit('plugin.' . $action, ['plugin' => $plugin, 'ip' => self::ip()]);
    }
    public static function onOptionUpdate(string $option, $old, $new): void {
        $critical = ['siteurl', 'home', 'admin_email', 'users_can_register', 'default_role',
                     'template', 'stylesheet', 'active_plugins'];
        if (!in_array($option, $critical, true)) return;
        if ($old === $new) return;
        aegis_incident($option === 'default_role' && $new === 'administrator' ? 'critical' : 'high',
            'config_drift', 'Critical option changed: ' . $option,
            'Changed from ' . substr(json_encode($old) ?: '', 0, 200) . ' to '
            . substr(json_encode($new) ?: '', 0, 200) . ' by '
            . (is_user_logged_in() ? wp_get_current_user()->user_login : 'system') . ' from ' . self::ip() . '.',
            'option:' . $option . ':' . date('YmdH'), ['option' => $option]);
        aegis_audit('option.changed', ['option' => $option, 'ip' => self::ip()]);
    }
}
SV_Aegis_Guard::boot();
