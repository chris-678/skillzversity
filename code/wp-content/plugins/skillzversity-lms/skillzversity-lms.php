<?php
/**
 * Plugin Name: Skillzversity LMS
 * Plugin URI: https://skillzversity.com
 * Description: Custom learning management system for Skillzversity — courses, lessons, quizzes, WooCommerce enrollments, certificates and an AI tutor. Replaces Tutor LMS.
 * Version: 1.0.2
 * Author: Skillzversity
 * Author URI: https://skillzversity.com
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: skillzversity-lms
 * Domain Path: /languages
 * Requires at least: 6.0
 * Requires PHP: 8.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SV_LMS_VERSION', '1.0.2' );
define( 'SV_LMS_FILE', __FILE__ );
define( 'SV_LMS_DIR', plugin_dir_path( __FILE__ ) );
define( 'SV_LMS_URL', plugin_dir_url( __FILE__ ) );
define( 'SV_LMS_BASENAME', plugin_basename( __FILE__ ) );

require_once SV_LMS_DIR . 'includes/class-sv-db.php';
require_once SV_LMS_DIR . 'includes/class-sv-installer.php';
require_once SV_LMS_DIR . 'includes/class-sv-cpt.php';
require_once SV_LMS_DIR . 'includes/class-sv-certificates.php';
require_once SV_LMS_DIR . 'includes/class-sv-enrollment.php';
require_once SV_LMS_DIR . 'includes/class-sv-progress.php';
require_once SV_LMS_DIR . 'includes/class-sv-ai.php';
require_once SV_LMS_DIR . 'includes/class-sv-quiz.php';
require_once SV_LMS_DIR . 'includes/class-sv-woocommerce.php';
require_once SV_LMS_DIR . 'includes/class-sv-rest.php';
require_once SV_LMS_DIR . 'includes/class-sv-chat.php';
require_once SV_LMS_DIR . 'includes/class-sv-shortcodes.php';
require_once SV_LMS_DIR . 'includes/class-sv-admin.php';
require_once SV_LMS_DIR . 'includes/class-sv-migration.php';
require_once SV_LMS_DIR . 'includes/class-sv-lms.php';
// Phase 2 modules (Tutor Pro parity).
require_once SV_LMS_DIR . 'includes/phase2/class-sv-p2a-core.php';
require_once SV_LMS_DIR . 'includes/phase2/class-sv-p2-commerce.php';
require_once SV_LMS_DIR . 'includes/phase2/class-sv-p2-students.php';
require_once SV_LMS_DIR . 'includes/phase2/class-sv-p2-subscriptions.php';
require_once SV_LMS_DIR . 'includes/phase2/class-sv-p2a-migration.php';
require_once SV_LMS_DIR . 'includes/phase2/class-sv-p2-db.php';
require_once SV_LMS_DIR . 'includes/phase2/class-sv-p2b-core.php';
require_once SV_LMS_DIR . 'includes/phase2/class-sv-p2-drip.php';
require_once SV_LMS_DIR . 'includes/phase2/class-sv-p2-announcements.php';
require_once SV_LMS_DIR . 'includes/phase2/class-sv-p2-assignments.php';
require_once SV_LMS_DIR . 'includes/phase2/class-sv-p2-quiz-attempts.php';
require_once SV_LMS_DIR . 'includes/phase2/class-sv-p2-qa.php';
require_once SV_LMS_DIR . 'includes/phase2/class-sv-p2-reviews.php';
require_once SV_LMS_DIR . 'includes/phase2/class-sv-p2-live.php';
require_once SV_LMS_DIR . 'includes/phase2/class-sv-p2-player.php';
require_once SV_LMS_DIR . 'includes/phase2/class-sv-p2-migrate-history.php';
require_once SV_LMS_DIR . 'includes/phase2/class-sv-p2-tools.php';
require_once SV_LMS_DIR . 'includes/phase2/class-sv-p2-reports.php';
require_once SV_LMS_DIR . 'includes/phase2/class-sv-p2-instructors.php';
require_once SV_LMS_DIR . 'includes/phase2/class-sv-p2-notifications.php';
require_once SV_LMS_DIR . 'includes/phase2/class-sv-p2-pdf.php';
// Tutor-style admin replica.
require_once SV_LMS_DIR . 'includes/replica/class-sv-replica-core.php';
foreach ( array( 'class-sv-replica-quiz.php', 'class-sv-replica-courses.php', 'class-sv-replica-taxonomy.php', 'class-sv-replica-commerce.php', 'class-sv-replica-students.php', 'class-sv-replica-learning.php', 'class-sv-replica-reports.php', 'class-sv-replica-gradebook.php', 'class-sv-replica-instructors.php', 'class-sv-replica-integrations.php', 'class-sv-replica-tools.php', 'class-sv-replica-frontend.php' ) as $sv_replica_file ) {
	if ( file_exists( SV_LMS_DIR . 'includes/replica/' . $sv_replica_file ) ) {
		require_once SV_LMS_DIR . 'includes/replica/' . $sv_replica_file;
	}
}
// Unified settings (Tutor-style) + enforcement.
require_once SV_LMS_DIR . 'includes/settings/class-sv-settings.php';
require_once SV_LMS_DIR . 'includes/settings/class-sv-settings-render.php';
foreach ( array( 'class-sv-settings-enforcement.php', 'class-sv-settings-commerce.php', 'class-sv-settings-cert.php', 'class-sv-settings-email.php', 'class-sv-notifications-center.php', 'class-sv-2fa.php', 'class-sv-registration.php', 'class-sv-email-verification.php' ) as $sv_settings_file ) {
	if ( file_exists( SV_LMS_DIR . 'includes/settings/' . $sv_settings_file ) ) {
		require_once SV_LMS_DIR . 'includes/settings/' . $sv_settings_file;
	}
}

/**
 * Activation: tables, CPTs, roles, rewrites.
 */
function sv_lms_activate() {
	SV_CPT::register_post_types();
	SV_CPT::register_taxonomies();
	// Schema (all modules), roles, required pages, front-page wiring
	// and the fresh-install registration default. Idempotent: on a
	// site that already has its pages/settings this is a no-op.
	SV_Installer::run();
	SV_LMS::add_rewrite_rules();
	flush_rewrite_rules();
	update_option( 'sv_lms_version', SV_LMS_VERSION );
}
register_activation_hook( __FILE__, 'sv_lms_activate' );

/**
 * Deactivation: flush rewrites only (data is preserved).
 */
function sv_lms_deactivate() {
	// Unschedule LMS cron events so deactivation leaves nothing
	// behind (data and roles are preserved). Single-event mail
	// batches are cleared too; they re-arm on reactivation.
	foreach ( array( 'sv_p2_live_reminders', 'sv_p2_subscription_daily', 'sv_purge_unverified_accounts', 'sv_p2_process_mail_queue', 'sv_p2_live_reminder_batch', 'sv_p2_announcement_email', 'svr_announcement_email' ) as $sv_hook ) {
		wp_clear_scheduled_hook( $sv_hook );
	}
	flush_rewrite_rules();
}
register_deactivation_hook( __FILE__, 'sv_lms_deactivate' );

/**
 * Boot the plugin.
 */
function sv_lms_boot() {
	// Textdomain loads on init: loading on plugins_loaded triggers
	// WP 6.7+ "_load_textdomain_just_in_time" notices (IU-11).
	add_action( 'init', static function () {
		load_plugin_textdomain( 'skillzversity-lms', false, dirname( SV_LMS_BASENAME ) . '/languages' );
	} );
		SV_LMS::instance();
	SV_P2A_Core::register();
	SV_P2_Commerce::register();
	SV_P2_Students::register();
	SV_P2_Subscriptions::register();
	SV_P2A_Migration::register();
	SV_P2B_Core::register_all();
	SV_P2_Tools::register();
	SV_P2_Reports::register();
	SV_P2_Instructors::register();
	SV_P2_Notifications::register();
	SV_P2_PDF::register();
	SV_Replica_Core::register();
	SV_Settings::register();
	if ( class_exists( 'SV_Settings_Enforcement' ) ) {
		SV_Settings_Enforcement::register();
	}
	if ( class_exists( 'SV_Settings_Commerce' ) ) {
		SV_Settings_Commerce::register();
	}
	if ( class_exists( 'SV_Settings_Cert' ) ) {
		SV_Settings_Cert::register();
	}
	if ( class_exists( 'SV_Settings_Email' ) ) {
		SV_Settings_Email::register();
	}
	if ( class_exists( 'SV_Notifications_Center' ) ) {
		SV_Notifications_Center::register();
	}
	if ( class_exists( 'SV_2FA' ) ) {
		SV_2FA::register();
	}
	if ( class_exists( 'SV_Registration' ) ) {
		SV_Registration::register();
	}
	if ( class_exists( 'SV_Email_Verification' ) ) {
		SV_Email_Verification::register();
	}
}
add_action( 'plugins_loaded', 'sv_lms_boot' );

// Theme activated after the LMS: assign page templates to any
// installer-created pages still using shortcode fallback content.
add_action( 'after_switch_theme', static function () {
	SV_Installer::run();
} );

/**
 * WP-CLI: wp sv migrate-tutor [--dry-run]
 */
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	WP_CLI::add_command( 'sv migrate-tutor', function ( $args, $assoc_args ) {
		$dry_run = isset( $assoc_args['dry-run'] );
		$result  = SV_Migration::run( $dry_run );
		foreach ( $result['log'] as $line ) {
			WP_CLI::log( $line );
		}
		if ( ! empty( $result['errors'] ) ) {
			foreach ( $result['errors'] as $err ) {
				WP_CLI::warning( $err );
			}
		}
		WP_CLI::success( sprintf(
			'Migration %s complete. Courses: %d, Lessons: %d, Quizzes: %d, Enrollments: %d, Progress: %d, Skipped: %d',
			$dry_run ? '(dry-run) ' : '',
			$result['counts']['courses'],
			$result['counts']['lessons'],
			$result['counts']['quizzes'],
			$result['counts']['enrollments'],
			$result['counts']['progress'],
			$result['counts']['skipped']
		) );
	} );
}
