<?php
/**
 * Partner mode aggregate stats, same pattern as sv-resume-builder.
 * A partner link (?partner=code) tags practice sessions. Only aggregate
 * counts are stored: started, finished, downloaded, average score
 * movement and top tracks. No names, emails, answers or any
 * individual-level data is ever recorded here.
 */
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

final class SVIP_Partner {

    public const OPTION = 'svip_partner_stats';
    private const EVENTS = ['started', 'finished', 'downloaded'];

    public static function sanitize_code($raw): string {
        $code = strtolower(sanitize_key((string) $raw));
        return preg_match('/^[a-z0-9][a-z0-9_-]{1,39}$/', $code) ? $code : '';
    }

    public static function record(string $code, string $event, string $track = '', ?int $movement = null): bool {
        $code = self::sanitize_code($code);
        if ($code === '' || !in_array($event, self::EVENTS, true)) {
            return false;
        }
        $ip = '';
        foreach (['HTTP_CF_CONNECTING_IP', 'REMOTE_ADDR'] as $key) { // X-Forwarded-For is forgeable; never trusted
            $raw = (string) ($_SERVER[$key] ?? '');
            $candidate = trim(explode(',', $raw)[0]);
            if (filter_var($candidate, FILTER_VALIDATE_IP)) {
                $ip = $candidate;
                break;
            }
        }
        global $wpdb;
        $lockName = 'svip_partner_' . substr(hash('sha256', $code), 0, 32);
        $got = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lockName, 10));
        $locked = ((string) $got === '1');
        if (!$locked) {
            return false;
        }
        register_shutdown_function(static function () use ($lockName): void {
            global $wpdb;
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lockName));
        });
        $guardKey = 'svip_pev_' . current_time('Ymd') . '_' . hash('sha256', $ip . '|' . wp_salt());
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
            $stats[$code] = ['started' => 0, 'finished' => 0, 'downloaded' => 0, 'move_sum' => 0, 'move_count' => 0, 'tracks' => [], 'last' => ''];
        }
        $stats[$code][$event] = (int) ($stats[$code][$event] ?? 0) + 1;
        if ($event === 'finished') {
            if ($movement !== null && $movement >= -100 && $movement <= 100) {
                $stats[$code]['move_sum'] = (int) $stats[$code]['move_sum'] + $movement;
                $stats[$code]['move_count'] = (int) $stats[$code]['move_count'] + 1;
            }
            $track = mb_substr(trim($track), 0, 60);
            if ($track !== '') {
                $tracks = is_array($stats[$code]['tracks'] ?? null) ? $stats[$code]['tracks'] : [];
                $tracks[$track] = (int) ($tracks[$track] ?? 0) + 1;
                arsort($tracks);
                $stats[$code]['tracks'] = array_slice($tracks, 0, 20, true);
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
                'Interview Practice Partner Report',
                'Interview Partner Report',
                'manage_options',
                'svip-partner-report',
                [self::class, 'render_admin']
            );
        });
        add_action('admin_post_svip_partner_csv', [self::class, 'download_csv']);
    }

    public static function render_admin(): void {
        if (!current_user_can('manage_options')) {
            wp_die('Not allowed.');
        }
        $stats = self::all();
        echo '<div class="wrap"><h1>Interview Practice Partner Report</h1>';
        echo '<p>Aggregate counts only. No names, emails or answers are stored for partners. '
            . 'Share a partner link like <code>' . esc_html(home_url('/tools/interview-practice/?partner=skillsforchange')) . '</code> '
            . 'and that partner appears here after the first session.</p>';
        if (!$stats) {
            echo '<p>No partner sessions recorded yet.</p></div>';
            return;
        }
        echo '<table class="widefat striped"><thead><tr>'
            . '<th>Partner code</th><th>Started</th><th>Finished</th><th>Downloaded</th>'
            . '<th>Finish rate</th><th>Average score movement</th><th>Top tracks</th><th>Last activity</th>'
            . '</tr></thead><tbody>';
        foreach ($stats as $code => $row) {
            $started = (int) ($row['started'] ?? 0);
            $finished = (int) ($row['finished'] ?? 0);
            $rate = $started > 0 ? round($finished * 100 / $started) . '%' : '—';
            $avg = ((int) ($row['move_count'] ?? 0)) > 0
                ? (string) round(((int) $row['move_sum']) / max(1, (int) $row['move_count']))
                : '—';
            $tracks = [];
            foreach ((array) ($row['tracks'] ?? []) as $track => $n) {
                $tracks[] = $track . ' (' . (int) $n . ')';
                if (count($tracks) >= 5) {
                    break;
                }
            }
            echo '<tr><td><code>' . esc_html((string) $code) . '</code></td>'
                . '<td>' . $started . '</td><td>' . $finished . '</td><td>' . (int) ($row['downloaded'] ?? 0) . '</td>'
                . '<td>' . esc_html($rate) . '</td><td>' . esc_html($avg) . '</td>'
                . '<td>' . esc_html(implode(', ', $tracks)) . '</td>'
                . '<td>' . esc_html((string) ($row['last'] ?? '')) . '</td></tr>';
        }
        echo '</tbody></table>';
        $url = wp_nonce_url(admin_url('admin-post.php?action=svip_partner_csv'), 'svip_partner_csv');
        echo '<p><a class="button" href="' . esc_url($url) . '">Download CSV</a></p></div>';
    }

    public static function download_csv(): void {
        if (!current_user_can('manage_options')) {
            wp_die('Not allowed.');
        }
        check_admin_referer('svip_partner_csv');
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="interview-practice-partner-report.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['partner', 'started', 'finished', 'downloaded', 'average_score_movement', 'top_tracks', 'last_activity']);
        foreach (self::all() as $code => $row) {
            $avg = ((int) ($row['move_count'] ?? 0)) > 0
                ? round(((int) $row['move_sum']) / max(1, (int) $row['move_count']))
                : '';
            $tracks = [];
            foreach ((array) ($row['tracks'] ?? []) as $track => $n) {
                $tracks[] = $track . ' (' . (int) $n . ')';
            }
            fputcsv($out, [$code, (int) ($row['started'] ?? 0), (int) ($row['finished'] ?? 0), (int) ($row['downloaded'] ?? 0), $avg, implode('; ', $tracks), (string) ($row['last'] ?? '')]);
        }
        fclose($out);
        exit;
    }
}
