<?php
/**
 * Phase 2 (Workstream B) — database schema.
 *
 * Tables (all prefixed via SV_DB::table()):
 *  - announcements          course announcements
 *  - assignment_submissions student assignment submissions + grades
 *  - qa                     per-lesson Q&A threads
 *  - reviews                course reviews
 *  - live_sessions          scheduled live classes (link-based)
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_P2_DB {

	const VERSION = '1.0.0';
	const OPTION  = 'sv_p2b_db_version';

	public static function register() {
		add_action( 'init', array( __CLASS__, 'maybe_install' ), 5 );
		add_action( 'admin_init', array( __CLASS__, 'maybe_install' ) );
	}

	public static function maybe_install() {
		if ( get_option( self::OPTION ) !== self::VERSION ) {
			self::create_tables();
			update_option( self::OPTION, self::VERSION );
		}
	}

	public static function create_tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset      = $wpdb->get_charset_collate();
		$announce     = SV_DB::table( 'announcements' );
		$submissions  = SV_DB::table( 'assignment_submissions' );
		$qa           = SV_DB::table( 'qa' );
		$reviews      = SV_DB::table( 'reviews' );
		$live         = SV_DB::table( 'live_sessions' );

		$sql = array();

		$sql[] = "CREATE TABLE {$announce} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			course_id BIGINT UNSIGNED NOT NULL,
			author_id BIGINT UNSIGNED NOT NULL,
			title VARCHAR(255) NOT NULL DEFAULT '',
			body LONGTEXT NULL,
			pinned TINYINT(1) NOT NULL DEFAULT 0,
			email_students TINYINT(1) NOT NULL DEFAULT 0,
			email_offset INT UNSIGNED NOT NULL DEFAULT 0,
			email_sent_at DATETIME NULL,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at DATETIME NULL,
			PRIMARY KEY (id),
			KEY course_pinned_created (course_id, pinned, created_at),
			KEY author_id (author_id)
		) {$charset};";

		$sql[] = "CREATE TABLE {$submissions} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			lesson_id BIGINT UNSIGNED NOT NULL,
			course_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			user_id BIGINT UNSIGNED NOT NULL,
			body LONGTEXT NULL,
			file_path VARCHAR(255) NOT NULL DEFAULT '',
			file_name VARCHAR(255) NOT NULL DEFAULT '',
			file_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
			status VARCHAR(20) NOT NULL DEFAULT 'submitted',
			score DECIMAL(5,2) NULL,
			passed TINYINT(1) NULL,
			feedback LONGTEXT NULL,
			graded_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
			graded_at DATETIME NULL,
			submitted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at DATETIME NULL,
			PRIMARY KEY (id),
			UNIQUE KEY user_lesson (user_id, lesson_id),
			KEY lesson_status (lesson_id, status),
			KEY course_status (course_id, status),
			KEY user_id (user_id)
		) {$charset};";

		$sql[] = "CREATE TABLE {$qa} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			lesson_id BIGINT UNSIGNED NOT NULL,
			course_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			user_id BIGINT UNSIGNED NOT NULL,
			parent_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			body LONGTEXT NULL,
			resolved TINYINT(1) NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at DATETIME NULL,
			PRIMARY KEY (id),
			KEY lesson_parent (lesson_id, parent_id),
			KEY course_id (course_id),
			KEY user_id (user_id),
			KEY parent_id (parent_id)
		) {$charset};";

		$sql[] = "CREATE TABLE {$reviews} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			course_id BIGINT UNSIGNED NOT NULL,
			user_id BIGINT UNSIGNED NOT NULL,
			rating TINYINT UNSIGNED NOT NULL DEFAULT 5,
			title VARCHAR(255) NOT NULL DEFAULT '',
			body LONGTEXT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'pending',
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at DATETIME NULL,
			PRIMARY KEY (id),
			UNIQUE KEY user_course (user_id, course_id),
			KEY course_status (course_id, status),
			KEY user_id (user_id)
		) {$charset};";

		$sql[] = "CREATE TABLE {$live} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			course_id BIGINT UNSIGNED NOT NULL,
			lesson_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			host_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			title VARCHAR(255) NOT NULL DEFAULT '',
			description TEXT NULL,
			starts_at DATETIME NOT NULL,
			ends_at DATETIME NOT NULL,
			platform VARCHAR(20) NOT NULL DEFAULT 'other',
			join_url VARCHAR(255) NOT NULL DEFAULT '',
			reminder_sent TINYINT(1) NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			KEY course_starts (course_id, starts_at),
			KEY starts_at (starts_at)
		) {$charset};";

		foreach ( $sql as $query ) {
			dbDelta( $query );
		}
	}

	public static function tables_exist() {
		global $wpdb;
		foreach ( array( 'announcements', 'assignment_submissions', 'qa', 'reviews', 'live_sessions' ) as $t ) {
			$table = SV_DB::table( $t );
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $found !== $table ) {
				return false;
			}
		}
		return true;
	}
}
