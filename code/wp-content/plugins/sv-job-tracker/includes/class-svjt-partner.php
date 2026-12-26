<?php
/**
 * Partner mode aggregate stats, same pattern as sv-resume-builder and
 * sv-interview-practice. A partner link (?partner=code) tags tracker
 * activity. Only aggregate counts are stored: jobs added, applied,
 * interview stage, offers, top roles. No names, emails, resumes or
 * any individual-level data is ever recorded here.
 */
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

final class SVJT_Partner {

    public const OPTION = 'svjt_partner_stats';
    private const EVENTS = ['added', 'applied', 'interview', 'offer'];

    public static function sanitize_code($raw): string {
        $code = strtolower(sanitize_key((string) $raw));
        return preg_match('/^[a-z0-9][a-z0-9_-]{1,39}$/', $code) ? $code : '';
    }

    public static function record(string $code, string $event, string $role = ''): bool {
        $code = self::sanitize_code($code);
        if ($code === '' || !in_array($event, self::EVENTS, true)) {
            return false;
        }
        $ip = class_exists('Skillzversity\JobTracker\Plugin')
            ? \Skillzversity\JobTracker\Plugin::client_ip()
            : trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        $guardKey = 'svjt_pev_' . current_time('Ymd') . '_' . hash('sha256', $ip . '|' . wp_salt());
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
            $stats[$code] = ['added' => 0, 'applied' => 0, 'interview' => 0, 'offer' => 0, 'roles' => [], 'last' => ''];
        }
        $stats[$code][$event] = (int) ($stats[$code][$event] ?? 0) + 1;
        if ($event === 'added') {
            $role = mb_substr(trim($role), 0, 60);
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

    /** Undo one aggregate event when its job is deleted (JT S-2). */
    public static function decrement(string $code, string $event, string $role = ''): void {
        $code = self::sanitize_code($code);
        if ($code === '' || !in_array($event, self::EVENTS, true)) {
            return;
        }
        $stats = get_option(self::OPTION, []);
        if (!is_array($stats) || !isset($stats[$code])) {
            return;
        }
        $stats[$code][$event] = max(0, (int) ($stats[$code][$event] ?? 0) - 1);
        if ($event === 'added' && $role !== '' && isset($stats[$code]['roles'][$role])) {
            $stats[$code]['roles'][$role] = max(0, (int) $stats[$code]['roles'][$role] - 1);
            if ($stats[$code]['roles'][$role] === 0) {
                unset($stats[$code]['roles'][$role]);
            }
        }
        update_option(self::OPTION, $stats, false);
    }

    /** Admin purge of one partner code, for test tags (JT S-2, CA-16). */
    public static function purge(string $code): bool {
        $code = self::sanitize_code($code);
        $stats = get_option(self::OPTION, []);
        if ($code === '' || !is_array($stats) || !isset($stats[$code])) {
            return false;
        }
        unset($stats[$code]);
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
                'Job Tracker Partner Report',
                'Job Tracker Partner Report',
                'manage_options',
                'svjt-partner-report',
                [self::class, 'render_admin']
            );
        });
        add_action('admin_post_svjt_partner_csv', [self::class, 'download_csv']);
        add_action('admin_post_svjt_partner_purge', [self::class, 'handle_purge']);
    }

    public static function render_admin(): void {
        if (!current_user_can('manage_options')) {
            wp_die('Not allowed.');
        }
        $stats = self::all();
        echo '<div class="wrap"><h1>Job Tracker Partner Report</h1>';
        echo '<p>Aggregate counts only. No names, emails or resumes are stored for partners. '
            . 'Share a partner link like <code>' . esc_html(home_url('/tools/job-tracker/?partner=skillsforchange')) . '</code> '
            . 'and that partner appears here after the first tracked job.</p>';
        if (!$stats) {
            echo '<p>No partner tracker activity recorded yet.</p></div>';
            return;
        }
        echo '<table class="widefat striped"><thead><tr>'
            . '<th>Partner code</th><th>Jobs added</th><th>Applied</th><th>Interview stage</th><th>Offers</th>'
            . '<th>Top roles</th><th>Last activity</th>'
            . '</tr></thead><tbody>';
        foreach ($stats as $code => $row) {
            $roles = [];
            foreach ((array) ($row['roles'] ?? []) as $role => $n) {
                $roles[] = $role . ' (' . (int) $n . ')';
                if (count($roles) >= 5) {
                    break;
                }
            }
            echo '<tr><td><code>' . esc_html((string) $code) . '</code></td>'
                . '<td>' . (int) ($row['added'] ?? 0) . '</td>'
                . '<td>' . (int) ($row['applied'] ?? 0) . '</td>'
                . '<td>' . (int) ($row['interview'] ?? 0) . '</td>'
                . '<td>' . (int) ($row['offer'] ?? 0) . '</td>'
                . '<td>' . esc_html(implode(', ', $roles)) . '</td>'
                . '<td>' . esc_html((string) ($row['last'] ?? '')) . '</td></tr>';
        }
        echo '</tbody></table>';
        $url = wp_nonce_url(admin_url('admin-post.php?action=svjt_partner_csv'), 'svjt_partner_csv');
        echo '<p><a class="button" href="' . esc_url($url) . '">Download CSV</a></p>';
        echo '<h2>Purge a partner code</h2><p>Removes aggregate counts for one code, for example a test tag.</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="svjt_partner_purge">';
        wp_nonce_field('svjt_partner_purge');
        echo '<input type="text" name="partner_code" placeholder="partner code"> ';
        echo '<button type="submit" class="button">Purge counts</button></form></div>';
    }

    public static function handle_purge(): void {
        if (!current_user_can('manage_options')) {
            wp_die('Not allowed.');
        }
        check_admin_referer('svjt_partner_purge');
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked above.
        $code = isset($_POST['partner_code']) ? sanitize_text_field(wp_unslash((string) $_POST['partner_code'])) : '';
        self::purge($code);
        wp_safe_redirect(admin_url('tools.php?page=svjt-partner-report'));
        exit;
    }

    public static function download_csv(): void {
        if (!current_user_can('manage_options')) {
            wp_die('Not allowed.');
        }
        check_admin_referer('svjt_partner_csv');
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="job-tracker-partner-report.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['partner', 'jobs_added', 'applied', 'interview_stage', 'offers', 'top_roles', 'last_activity']);
        foreach (self::all() as $code => $row) {
            $roles = [];
            foreach ((array) ($row['roles'] ?? []) as $role => $n) {
                $roles[] = $role . ' (' . (int) $n . ')';
            }
            fputcsv($out, [$code, (int) ($row['added'] ?? 0), (int) ($row['applied'] ?? 0), (int) ($row['interview'] ?? 0), (int) ($row['offer'] ?? 0), implode('; ', $roles), (string) ($row['last'] ?? '')]);
        }
        fclose($out);
        exit;
    }
}
