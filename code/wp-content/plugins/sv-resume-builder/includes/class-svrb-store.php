<?php
/**
 * Owner-scoped storage for Resume Builder translations + usage counter.
 * Free and unlimited for now (Chris, 2026-12-20): usage is counted for
 * future monetization data but never blocks a student. A config flag
 * (svrb_limit_enabled, default off) can re-enable a cap later.
 */
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

final class SVRB_Store {

    public const DB_VERSION = '1';
    public const OPTION_DB = 'svrb_db_version';
    public const OPTION_LIMIT_ENABLED = 'svrb_limit_enabled';
    public const OPTION_LIMIT = 'svrb_translation_limit';

    public static function table(): string {
        global $wpdb;
        return $wpdb->prefix . 'sv_resume_translations';
    }

    public static function usage_table(): string {
        global $wpdb;
        return $wpdb->prefix . 'sv_resume_usage';
    }

    public static function install(): void {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        $t = self::table();
        $u = self::usage_table();
        dbDelta("CREATE TABLE {$t} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NOT NULL,
            title VARCHAR(255) NOT NULL DEFAULT '',
            original_text LONGTEXT NOT NULL,
            job_description LONGTEXT NOT NULL,
            result_json LONGTEXT NOT NULL,
            score_before INT NULL,
            score_after INT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY user_id (user_id)
        ) {$charset};");
        dbDelta("CREATE TABLE {$u} (
            user_id BIGINT UNSIGNED NOT NULL,
            translations_used INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY  (user_id)
        ) {$charset};");
        update_option(self::OPTION_DB, self::DB_VERSION);
        if (get_option(self::OPTION_LIMIT_ENABLED, null) === null) {
            update_option(self::OPTION_LIMIT_ENABLED, 0);
        }
        if (get_option(self::OPTION_LIMIT, null) === null) {
            update_option(self::OPTION_LIMIT, 3);
        }
    }

    public static function limit_enabled(): bool {
        return (bool) get_option(self::OPTION_LIMIT_ENABLED, 0);
    }

    public static function limit(): int {
        return max(1, (int) get_option(self::OPTION_LIMIT, 3));
    }

    public static function usage(int $userId): array {
        global $wpdb;
        $used = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT translations_used FROM ' . self::usage_table() . ' WHERE user_id = %d',
            $userId
        ));
        $enabled = self::limit_enabled();
        $limit = self::limit();
        return [
            'used' => $used,
            'limitEnabled' => $enabled,
            'limit' => $limit,
            'remaining' => $enabled ? max(0, $limit - $used) : null,
            'unlimited' => !$enabled,
        ];
    }

    public static function at_limit(int $userId): bool {
        if (!self::limit_enabled()) {
            return false;
        }
        $u = self::usage($userId);
        return $u['used'] >= $u['limit'];
    }

    public static function increment_usage(int $userId): void {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . self::usage_table() . ' (user_id, translations_used) VALUES (%d, 1) ON DUPLICATE KEY UPDATE translations_used = translations_used + 1',
            $userId
        ));
    }

    public static function insert(int $userId, string $title, string $original, string $job, array $result, ?int $scoreBefore, ?int $scoreAfter): int {
        global $wpdb;
        $now = current_time('mysql');
        $wpdb->insert(self::table(), [
            'user_id' => $userId,
            'title' => mb_substr($title, 0, 255),
            'original_text' => $original,
            'job_description' => $job,
            'result_json' => wp_json_encode($result),
            'score_before' => $scoreBefore,
            'score_after' => $scoreAfter,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        return (int) $wpdb->insert_id;
    }

    public static function get(int $id, int $userId): ?array {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM ' . self::table() . ' WHERE id = %d AND user_id = %d',
            $id,
            $userId
        ), ARRAY_A);
        return $row ?: null;
    }

    public static function list_for_user(int $userId, int $limit = 50): array {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . self::table() . ' WHERE user_id = %d ORDER BY id DESC LIMIT %d',
            $userId,
            $limit
        ), ARRAY_A);
        return $rows ?: [];
    }

    public static function update_result(int $id, int $userId, array $result, ?int $scoreBefore, ?int $scoreAfter): bool {
        global $wpdb;
        $ok = $wpdb->update(self::table(), [
            'result_json' => wp_json_encode($result),
            'score_before' => $scoreBefore,
            'score_after' => $scoreAfter,
            'updated_at' => current_time('mysql'),
        ], ['id' => $id, 'user_id' => $userId]);
        return $ok !== false;
    }

    public static function delete(int $id, int $userId): bool {
        global $wpdb;
        return (bool) $wpdb->delete(self::table(), ['id' => $id, 'user_id' => $userId]);
    }

    /** Deletes all translations + originals. Usage counter is retained (bare number) and disclosed in UI copy. */
    public static function delete_all(int $userId): int {
        global $wpdb;
        $count = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . self::table() . ' WHERE user_id = %d',
            $userId
        ));
        $wpdb->delete(self::table(), ['user_id' => $userId]);
        return $count;
    }

    /** Shape a DB row into the API translation object with fresh derived scores/gaps. */
    public static function present(array $row): ?array {
        $result = json_decode((string) $row['result_json'], true);
        if (!is_array($result) || !isset($result['resume'])) {
            return null;
        }
        $resume = SVRB_AI::sanitize_resume((array) $result['resume']);
        $keywords = SVRB_Scoring::dedupe_keywords((array) ($result['keywords'] ?? []));
        $derived = SVRB_Scoring::derive((string) $row['original_text'], $resume, $keywords);
        $hasJob = strlen(trim((string) $row['job_description'])) >= 80 && !empty($keywords);
        $warnings = (array) ($result['warnings'] ?? []);
        if (!empty($derived['unevidenced'])) {
            $warnings[] = 'These keywords are in your edited resume but not evidenced in your original, so they do not count toward your score or close gaps: '
                . implode(', ', $derived['unevidenced'])
                . '. Only keep skills you can prove in an interview.';
        }
        return [
            'id' => (int) $row['id'],
            'title' => (string) $row['title'],
            'originalText' => (string) $row['original_text'],
            'jobDescription' => (string) $row['job_description'],
            'hasJob' => $hasJob,
            'scoreBefore' => $derived['scoreBefore'],
            'scoreAfter' => $derived['scoreAfter'],
            'createdAt' => (string) $row['created_at'],
            'updatedAt' => (string) $row['updated_at'],
            'result' => [
                'resume' => $resume,
                'jobTitle' => (string) ($result['jobTitle'] ?? ''),
                'keywords' => $derived['keywords'],
                'chips' => $derived['chips'],
                'gaps' => SVRB_Catalogue::gap_report($derived['gaps']),
                'bulletUpgrades' => (array) ($result['bulletUpgrades'] ?? []),
                'formatNotes' => (array) ($result['formatNotes'] ?? []),
                'warnings' => $warnings,
            ],
        ];
    }
}
