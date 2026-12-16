<?php
/**
 * Database tables, roles and capabilities.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_DB {

	/** Table name helper (unprefixed short name -> full). */
	public static function table( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'sv_' . $name;
	}

	public static function create_tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$enrollments  = self::table( 'enrollments' );
		$progress     = self::table( 'progress' );
		$attempts     = self::table( 'quiz_attempts' );
		$certificates = self::table( 'certificates' );

		$sql = array();

		$sql[] = "CREATE TABLE {$enrollments} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT UNSIGNED NOT NULL,
			course_id BIGINT UNSIGNED NOT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'active',
			enrolled_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			completed_at DATETIME NULL,
			PRIMARY KEY (id),
			UNIQUE KEY user_course (user_id, course_id),
			KEY course_id (course_id),
			KEY status (status)
		) {$charset};";

		$sql[] = "CREATE TABLE {$progress} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT UNSIGNED NOT NULL,
			course_id BIGINT UNSIGNED NOT NULL,
			item_id BIGINT UNSIGNED NOT NULL,
			item_type VARCHAR(20) NOT NULL DEFAULT 'lesson',
			status VARCHAR(20) NOT NULL DEFAULT 'completed',
			completed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			UNIQUE KEY user_item (user_id, item_id),
			KEY user_course (user_id, course_id)
		) {$charset};";

		$sql[] = "CREATE TABLE {$attempts} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT UNSIGNED NOT NULL,
			quiz_id BIGINT UNSIGNED NOT NULL,
			course_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			score_percent DECIMAL(5,2) NOT NULL DEFAULT 0,
			passed TINYINT(1) NOT NULL DEFAULT 0,
			status VARCHAR(30) NOT NULL DEFAULT 'graded',
			answers LONGTEXT NULL,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			KEY user_quiz (user_id, quiz_id),
			KEY course_id (course_id)
		) {$charset};";

		$sql[] = "CREATE TABLE {$certificates} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT UNSIGNED NOT NULL,
			course_id BIGINT UNSIGNED NOT NULL,
			cert_code VARCHAR(32) NOT NULL,
			issued_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			UNIQUE KEY cert_code (cert_code),
			UNIQUE KEY user_course (user_id, course_id)
		) {$charset};";

		foreach ( $sql as $query ) {
			dbDelta( $query );
		}
	}

	public static function add_roles_and_caps() {
		// Instructor role.
		if ( ! get_role( 'sv_instructor' ) ) {
			add_role( 'sv_instructor', __( 'SV Instructor', 'skillzversity-lms' ), array(
				'read'              => true,
				'upload_files'      => true,
				'sv_manage_courses' => true,
				'sv_view_reports'   => true,
			) );
		}

		$caps = array(
			'sv_manage_courses',
			'sv_manage_enrollments',
			'sv_view_reports',
			'sv_manage_ai',
			'sv_run_migration',
		);

		foreach ( array( 'administrator' ) as $role_name ) {
			$role = get_role( $role_name );
			if ( $role ) {
				foreach ( $caps as $cap ) {
					$role->add_cap( $cap );
				}
			}
		}

		$instructor = get_role( 'sv_instructor' );
		if ( $instructor ) {
			$instructor->add_cap( 'sv_manage_courses' );
			$instructor->add_cap( 'sv_view_reports' );
			// Primitive caps so wp-admin list/create screens work for the sv_* CPTs.
			// map_meta_cap (SV_CPT) restricts edit/delete/publish of sv_* content to own items.
			foreach ( array( 'edit_posts', 'edit_published_posts', 'publish_posts', 'delete_posts', 'delete_published_posts' ) as $cap ) {
				$instructor->add_cap( $cap );
			}
		}
	}

	/** Whether tables exist (used by migration/status pages). */
	public static function tables_exist() {
		global $wpdb;
		foreach ( array( 'enrollments', 'progress', 'quiz_attempts', 'certificates' ) as $t ) {
			$table = self::table( $t );
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
			if ( $found !== $table ) {
				return false;
			}
		}
		return true;
	}
}
