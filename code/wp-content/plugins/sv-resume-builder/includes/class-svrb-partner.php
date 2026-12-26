<?php
/**
 * Partner mode aggregate stats (Chris approved 2026-12-24).
 * A partner link (?partner=code) tags No-Resume Builder sessions.
 * Only aggregate counts are stored: started, finished, downloaded,
 * average ATS score and top target roles. No names, emails, resumes
 * or any individual-level data is ever recorded here.
 */
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

final class SVRB_Partner {

    public const OPTION = 'svrb_partner_stats';
    private const EVENTS = ['started', 'finished', 'downloaded'];

    public static function sanitize_code($raw): string {
        $code = strtolower(sanitize_key((string) $raw));
        return preg_match('/^[a-z0-9][a-z0-9_-]{1,39}$/', $code) ? $code : '';
    }

    /** Signed one-day token proving a real page load with this partner code. */
    public static function issue_token(string $code): string {
        $code = self::sanitize_code($code);
        if ($code === '') {
            return '';
        }
        $payload = $code . '|' . current_time('Ymd');
        return hash_hmac('sha256', $payload, wp_salt());
    }

    public static function token_valid(string $code, string $token): bool {
        $expected = self::issue_token($code);
        return $expected !== '' && $token !== '' && hash_equals($expected, $token);
    }

    /** Only known role labels are stored; free text never enters aggregates. */
    public static function safe_role(string $role): string {
        $role = trim(preg_replace('/\s+/', ' ', $role));
        $known = ['Retail Sales Associate','Cashier','Warehouse Associate','Customer Service Representative','Administrative Assistant','Data Analyst','Digital Marketer','Personal Support Worker','Cleaner','Cook or Kitchen Helper','Driver','Security Guard','Teacher Assistant','IT Support','Bookkeeper','General Labourer'];
        foreach ($known as $k) {
            if (strcasecmp($role, $k) === 0) {
                return $k;
            }
        }
        // Server-derived job titles: letters, spaces and simple marks
        // only, no contact details, no long digit runs, capped length.
        if ($role !== '' && mb_strlen($role) <= 60
            && !preg_match('/@|https?:|www\.|\d{5,}/i', $role)
            && preg_match("/^[\p{L}][\p{L} \/&'’.-]*$/u", $role)) {
            return $role;
        }
        return $role === '' ? '' : 'Other role';
    }

    /**
     * Record an aggregate event. Client calls may only record "started"
     * with a valid signed token, once per token per day per IP.
     * "finished" and "downloaded" are recorded server-side only, from
     * a real translation/export, via record_server().
     */
    public static function record(string $code, string $event, string $role = '', ?int $ats = null, string $token = ''): bool {
        if ($event !== 'started' || !self::token_valid($code, $token)) {
            return false;
        }
        // One counted start per IP + partner code per day.
        $ip = '';
        foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR'] as $key) {
            $candidate = trim(explode(',', (string) ($_SERVER[$key] ?? ''))[0]);
            if (filter_var($candidate, FILTER_VALIDATE_IP)) {
                $ip = $candidate;
                break;
            }
        }
        $dedupeKey = 'svrb_pstart_' . current_time('Ymd') . '_' . hash('sha256', $ip . '|' . $code . '|' . wp_salt());
        if (get_option($dedupeKey, null) !== null) {
            return false;
        }
        update_option($dedupeKey, 1, false);
        return self::record_inner($code, $event, '', null);
    }

    public static function record_server(string $code, string $event, string $role = '', ?int $ats = null): bool {
        if (!in_array($event, ['finished', 'downloaded'], true)) {
            return false;
        }
        return self::record_inner($code, $event, self::safe_role($role), $ats);
    }

    private static function record_inner(string $code, string $event, string $role = '', ?int $ats = null): bool {
        $code = self::sanitize_code($code);
        if ($code === '' || !in_array($event, self::EVENTS, true)) {
            return false;
        }
        // Light abuse guard: cap counted events per hashed IP per day.
        $ip = '';
        foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR'] as $key) {
            $raw = (string) ($_SERVER[$key] ?? '');
            $candidate = trim(explode(',', $raw)[0]);
            if (filter_var($candidate, FILTER_VALIDATE_IP)) {
                $ip = $candidate;
                break;
            }
        }
        $guardKey = 'svrb_pev_' . current_time('Ymd') . '_' . hash('sha256', $ip . '|' . wp_salt());
        $count = (int) get_option($guardKey, 0);
        if ($count >= 200) {
            return false;
        }
        update_option($guardKey, $count + 1, false);

        $stats = get_option(self::OPTION, []);
        if (!is_array($stats)) {
            $stats = [];
        }
        if (!isset($stats[$code]) || !is_array($stats[$code])) {
            $stats[$code] = ['started' => 0, 'finished' => 0, 'downloaded' => 0, 'ats_sum' => 0, 'ats_count' => 0, 'roles' => [], 'last' => ''];
        }
        $stats[$code][$event] = (int) ($stats[$code][$event] ?? 0) + 1;
        if ($event === 'finished') {
            if ($ats !== null && $ats >= 0 && $ats <= 100) {
                $stats[$code]['ats_sum'] = (int) $stats[$code]['ats_sum'] + $ats;
                $stats[$code]['ats_count'] = (int) $stats[$code]['ats_count'] + 1;
            }
            $role = mb_substr(self::safe_role($role), 0, 60);
            if ($role !== '') {
                $roles = is_array($stats[$code]['roles'] ?? null) ? $stats[$code]['roles'] : [];
                $roles[$role] = (int) ($roles[$role] ?? 0) + 1;
                arsort($roles);
                $stats[$code]['roles'] = array_slice($roles, 0, 20, true);
            }
        }
        $stats[$code]['last'] = current_time('mysql');
        update_option(self::OPTION, $stats, false);
        return true;
    }

    public static function all(): array {
        $stats = get_option(self::OPTION, []);
        return is_array($stats) ? $stats : [];
    }

    public static function register_admin(): void {
        add_action('admin_menu', static function (): void {
            add_submenu_page(
                'tools.php',
                'Resume Builder Partner Report',
                'Resume Partner Report',
                'manage_options',
                'svrb-partner-report',
                [self::class, 'render_admin']
            );
        });
        add_action('admin_post_svrb_partner_csv', [self::class, 'download_csv']);
        add_action('admin_post_svrb_partner_purge', [self::class, 'purge']);
    }

    public static function render_admin(): void {
        if (!current_user_can('manage_options')) {
            wp_die('Not allowed.');
        }
        $stats = self::all();
        echo '<div class="wrap"><h1>Resume Builder Partner Report</h1>';
        echo '<p>Aggregate counts only. No names, emails or resumes are stored for partners. '
            . 'Share a partner link like <code>' . esc_html(home_url('/tools/resume-builder/?partner=skillsforchange')) . '</code> '
            . 'and that partner appears here after the first session.</p>';
        if (!$stats) {
            echo '<p>No partner sessions recorded yet.</p></div>';
            return;
        }
        echo '<table class="widefat striped"><thead><tr>'
            . '<th>Partner code</th><th>Started</th><th>Finished</th><th>Downloaded</th>'
            . '<th>Finish rate</th><th>Average ATS</th><th>Top target roles</th><th>Last activity</th>'
            . '</tr></thead><tbody>';
        foreach ($stats as $code => $row) {
            $started = (int) ($row['started'] ?? 0);
            $finished = (int) ($row['finished'] ?? 0);
            $rate = $started > 0 ? round($finished * 100 / $started) . '%' : '—';
            $avg = ((int) ($row['ats_count'] ?? 0)) > 0
                ? (string) round(((int) $row['ats_sum']) / max(1, (int) $row['ats_count']))
                : '—';
            $roles = [];
            foreach ((array) ($row['roles'] ?? []) as $role => $n) {
                $roles[] = $role . ' (' . (int) $n . ')';
                if (count($roles) >= 5) {
                    break;
                }
            }
            echo '<tr><td><code>' . esc_html((string) $code) . '</code></td>'
                . '<td>' . $started . '</td><td>' . $finished . '</td><td>' . (int) ($row['downloaded'] ?? 0) . '</td>'
                . '<td>' . esc_html($rate) . '</td><td>' . esc_html($avg) . '</td>'
                . '<td>' . esc_html(implode(', ', $roles)) . '</td>'
                . '<td>' . esc_html((string) ($row['last'] ?? '')) . '</td></tr>';
        }
        echo '</tbody></table>';
        $url = wp_nonce_url(admin_url('admin-post.php?action=svrb_partner_csv'), 'svrb_partner_csv');
        echo '<p><a class="button" href="' . esc_url($url) . '">Download CSV</a></p>';
        echo '<h2>Purge partner data</h2><p>Remove one partner code and all its aggregate counts (for example test data). This cannot be undone.</p>';
        foreach (array_keys($stats) as $code) {
            $purgeUrl = wp_nonce_url(admin_url('admin-post.php?action=svrb_partner_purge&code=' . rawurlencode((string) $code)), 'svrb_partner_purge');
            echo '<p><code>' . esc_html((string) $code) . '</code> <a class="button" href="' . esc_url($purgeUrl) . '">Purge ' . esc_html((string) $code) . '</a></p>';
        }
        echo '</div>';
    }

    public static function purge(): void {
        if (!current_user_can('manage_options')) {
            wp_die('Not allowed.');
        }
        check_admin_referer('svrb_partner_purge');
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce checked above.
        $code = isset($_GET['code']) ? self::sanitize_code(sanitize_text_field(wp_unslash((string) $_GET['code']))) : '';
        $stats = self::all();
        if ($code !== '' && isset($stats[$code])) {
            unset($stats[$code]);
            update_option(self::OPTION, $stats, false);
        }
        wp_safe_redirect(admin_url('tools.php?page=svrb-partner-report'));
        exit;
    }

    /** Spreadsheet formula-injection guard for CSV cells. */
    private static function csv_cell($value): string {
        $v = (string) $value;
        if ($v !== '' && preg_match('/^[=+\-@\t\r]/', $v)) {
            return "'" . $v;
        }
        return $v;
    }

    public static function download_csv(): void {
        if (!current_user_can('manage_options')) {
            wp_die('Not allowed.');
        }
        check_admin_referer('svrb_partner_csv');
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="resume-builder-partner-report.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['partner', 'started', 'finished', 'downloaded', 'average_ats', 'top_roles', 'last_activity']);
        foreach (self::all() as $code => $row) {
            $avg = ((int) ($row['ats_count'] ?? 0)) > 0
                ? round(((int) $row['ats_sum']) / max(1, (int) $row['ats_count']))
                : '';
            $roles = [];
            foreach ((array) ($row['roles'] ?? []) as $role => $n) {
                $roles[] = $role . ' (' . (int) $n . ')';
            }
            fputcsv($out, [self::csv_cell($code), (int) ($row['started'] ?? 0), (int) ($row['finished'] ?? 0), (int) ($row['downloaded'] ?? 0), $avg, self::csv_cell(implode('; ', $roles)), self::csv_cell((string) ($row['last'] ?? ''))]);
        }
        fclose($out);
        exit;
    }
}
