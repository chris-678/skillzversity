<?php
/**
 * Skillzversity LMS replica — Addons, Tools, What's New (segments 20–22).
 *
 * Addons: LMS-internal toggles (SV_Replica_Core::set_addon) + plugin-backed
 * toggles (activate/deactivate sv-* and infrastructure plugins).
 * Tools: Status, Import/Export (extends SV_P2_Tools course export/import),
 * Pages, REST API keys (sv_api_keys), Settings Log (sv_settings_log).
 * What's New: Skillzversity LMS 2.0 changelog.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_Replica_Tools {

	/** Authenticated API key row for the current REST request. */
	private static $api_key_row = null;

	public static function register() {
		add_action( 'wp_ajax_svr_addon_toggle', array( __CLASS__, 'ajax_addon_toggle' ) );
		add_action( 'wp_ajax_svr_api_key_generate', array( __CLASS__, 'ajax_api_key_generate' ) );
		add_action( 'wp_ajax_svr_api_key_revoke', array( __CLASS__, 'ajax_api_key_revoke' ) );
		add_action( 'wp_ajax_svr_page_create', array( __CLASS__, 'ajax_page_create' ) );
		add_action( 'wp_ajax_svr_pages_save', array( __CLASS__, 'ajax_pages_save' ) );
		add_action( 'admin_post_svr_export', array( __CLASS__, 'handle_export' ) );
		add_action( 'admin_post_svr_import', array( __CLASS__, 'handle_import' ) );
		// REST API key auth (fast short-circuit when no key headers present).
		add_filter( 'determine_current_user', array( __CLASS__, 'rest_authenticate' ), 20 );
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'rest_permission_gate' ), 10, 3 );
	}

	// =====================================================================
	// 20. Addons
	// =====================================================================

	/**
	 * Addon catalogue. type: core|internal|plugin.
	 * Internal keys map to SV_Replica_Core addons; plugin entries carry the
	 * plugin basename whose active state is the toggle.
	 */
	public static function addon_catalogue() {
		$settings = static function ( $tab ) {
			return admin_url( 'admin.php?page=sv-settings&tab=' . $tab );
		};
		return array(
			array( 'key' => 'core_lms', 'name' => __( 'Skillzversity LMS Core', 'skillzversity-lms' ), 'desc' => __( 'Courses, lessons, quizzes, enrollments and certificates — the LMS foundation.', 'skillzversity-lms' ), 'icon' => 'dashicons-welcome-learn-more', 'type' => 'core', 'link' => admin_url( 'admin.php?page=sv-courses' ) ),
			array( 'key' => 'email', 'name' => __( 'Email', 'skillzversity-lms' ), 'desc' => __( 'Enrollment, completion and announcement emails to students and instructors.', 'skillzversity-lms' ), 'icon' => 'dashicons-email-alt', 'type' => 'internal', 'link' => $settings( 'email' ) ),
			array( 'key' => 'gradebook', 'name' => __( 'Gradebook', 'skillzversity-lms' ), 'desc' => __( 'Per-course grades, grade scales and student grade reports.', 'skillzversity-lms' ), 'icon' => 'dashicons-list-view', 'type' => 'internal', 'link' => admin_url( 'admin.php?page=sv-gradebook' ) ),
			array( 'key' => 'certificate', 'name' => __( 'Certificate', 'skillzversity-lms' ), 'desc' => __( 'Completion certificates with public verification and QR codes.', 'skillzversity-lms' ), 'icon' => 'dashicons-awards', 'type' => 'internal', 'link' => $settings( 'certificate' ) ),
			array( 'key' => 'content_drip', 'name' => __( 'Content Drip', 'skillzversity-lms' ), 'desc' => __( 'Release lessons on a schedule after enrollment or on fixed dates.', 'skillzversity-lms' ), 'icon' => 'dashicons-calendar-alt', 'type' => 'internal', 'link' => $settings( 'course' ) ),
			array( 'key' => 'course_bundle', 'name' => __( 'Course Bundle', 'skillzversity-lms' ), 'desc' => __( 'Sell several courses together as one bundle product.', 'skillzversity-lms' ), 'icon' => 'dashicons-archive', 'type' => 'internal', 'link' => admin_url( 'admin.php?page=sv-courses&type=bundles' ) ),
			array( 'key' => 'assignments', 'name' => __( 'Assignments', 'skillzversity-lms' ), 'desc' => __( 'Student assignment submissions with instructor grading.', 'skillzversity-lms' ), 'icon' => 'dashicons-media-text', 'type' => 'internal', 'link' => admin_url( 'admin.php?page=sv-assignments' ) ),
			array( 'key' => 'quiz', 'name' => __( 'Quiz', 'skillzversity-lms' ), 'desc' => __( 'Quiz attempts, grading, feedback and retakes.', 'skillzversity-lms' ), 'icon' => 'dashicons-editor-help', 'type' => 'internal', 'link' => admin_url( 'admin.php?page=sv-quiz-attempts' ) ),
			array( 'key' => 'google_classroom', 'name' => __( 'Google Classroom', 'skillzversity-lms' ), 'desc' => __( 'Connect Google Classroom and link classes to LMS courses.', 'skillzversity-lms' ), 'icon' => 'dashicons-google', 'type' => 'internal', 'link' => admin_url( 'admin.php?page=sv-google-classroom' ) ),
			array( 'key' => 'zoom', 'name' => __( 'Zoom', 'skillzversity-lms' ), 'desc' => __( 'Create Zoom meetings for live lessons automatically.', 'skillzversity-lms' ), 'icon' => 'dashicons-video-alt3', 'type' => 'internal', 'link' => admin_url( 'admin.php?page=sv-zoom' ) ),
			array( 'key' => 'google_meet', 'name' => __( 'Google Meet', 'skillzversity-lms' ), 'desc' => __( 'Create Google Meet links for live lessons automatically.', 'skillzversity-lms' ), 'icon' => 'dashicons-video-alt2', 'type' => 'internal', 'link' => admin_url( 'admin.php?page=sv-google-meet' ) ),
			array( 'key' => 'calendar', 'name' => __( 'Calendar', 'skillzversity-lms' ), 'desc' => __( 'Student calendar of live sessions, assignment deadlines and lesson unlocks.', 'skillzversity-lms' ), 'icon' => 'dashicons-calendar', 'type' => 'internal', 'link' => admin_url( 'admin.php?page=sv-tools&tab=pages' ) ),
			array( 'key' => 'rest_api', 'name' => __( 'Rest API', 'skillzversity-lms' ), 'desc' => __( 'API keys for the sv-lms/v1 REST API (read/write permissions).', 'skillzversity-lms' ), 'icon' => 'dashicons-rest-api', 'type' => 'internal', 'link' => admin_url( 'admin.php?page=sv-tools&tab=rest-api' ) ),
			array( 'key' => 'multi_instructors', 'name' => __( 'Multi Instructors', 'skillzversity-lms' ), 'desc' => __( 'Assign several instructors to one course with shared earnings.', 'skillzversity-lms' ), 'icon' => 'dashicons-groups', 'type' => 'internal', 'link' => admin_url( 'admin.php?page=sv-instructors' ) ),
			array( 'key' => 'course_preview', 'name' => __( 'Course Preview', 'skillzversity-lms' ), 'desc' => __( 'Intro/preview videos and free preview lessons on course pages.', 'skillzversity-lms' ), 'icon' => 'dashicons-format-video', 'type' => 'internal', 'link' => $settings( 'course' ) ),
			array( 'key' => 'qa', 'name' => __( 'Q&A', 'skillzversity-lms' ), 'desc' => __( 'Lesson questions and answers between students and instructors.', 'skillzversity-lms' ), 'icon' => 'dashicons-format-chat', 'type' => 'internal', 'link' => admin_url( 'admin.php?page=sv-qa' ) ),
			array( 'key' => 'ai_studio', 'name' => __( 'AI Studio', 'skillzversity-lms' ), 'desc' => __( 'AI course outlines, quiz generation, summaries and the student AI tutor.', 'skillzversity-lms' ), 'icon' => 'dashicons-superhero-alt', 'type' => 'internal', 'link' => $settings( 'advanced' ) ),
			array( 'key' => 'social_login', 'name' => __( 'Social Login', 'skillzversity-lms' ), 'desc' => __( 'Sign in with Google and Facebook (sv-social-auth plugin).', 'skillzversity-lms' ), 'icon' => 'dashicons-share', 'type' => 'plugin', 'plugin' => 'sv-social-auth/sv-social-auth.php', 'link' => $settings( 'authentication' ) ),
			array( 'key' => 'community', 'name' => __( 'Community', 'skillzversity-lms' ), 'desc' => __( 'Member directory, profiles and activity feed (sv-community-lite plugin).', 'skillzversity-lms' ), 'icon' => 'dashicons-buddicons-community', 'type' => 'plugin', 'plugin' => 'sv-community-lite/sv-community-lite.php', 'link' => admin_url( 'admin.php?page=sv-community-lite' ) ),
			array( 'key' => 'newsletter', 'name' => __( 'Newsletter', 'skillzversity-lms' ), 'desc' => __( 'Subscribers, campaigns and double opt-in (sv-newsletter plugin).', 'skillzversity-lms' ), 'icon' => 'dashicons-email', 'type' => 'plugin', 'plugin' => 'sv-newsletter/sv-newsletter.php', 'link' => admin_url( 'admin.php?page=sv-newsletter' ) ),
			array( 'key' => 'seo', 'name' => __( 'SEO', 'skillzversity-lms' ), 'desc' => __( 'Titles, meta, sitemap and structured data (sv-seo plugin).', 'skillzversity-lms' ), 'icon' => 'dashicons-search', 'type' => 'plugin', 'plugin' => 'sv-seo/sv-seo.php', 'link' => admin_url( 'admin.php?page=sv-seo' ) ),
			array( 'key' => 'analytics', 'name' => __( 'Analytics', 'skillzversity-lms' ), 'desc' => __( 'GA4 tracking with LMS and purchase events (sv-analytics plugin).', 'skillzversity-lms' ), 'icon' => 'dashicons-chart-line', 'type' => 'plugin', 'plugin' => 'sv-analytics/sv-analytics.php', 'link' => admin_url( 'admin.php?page=sv-analytics' ) ),
			array( 'key' => 'backup', 'name' => __( 'Backup', 'skillzversity-lms' ), 'desc' => __( 'Scheduled site backups with restore (sv-backup plugin).', 'skillzversity-lms' ), 'icon' => 'dashicons-backup', 'type' => 'plugin', 'plugin' => 'sv-backup/sv-backup.php', 'link' => admin_url( 'admin.php?page=sv-backup' ) ),
			array( 'key' => 'guard', 'name' => __( 'Guard', 'skillzversity-lms' ), 'desc' => __( 'Hidden login, login limiting and security headers (sv-guard plugin).', 'skillzversity-lms' ), 'icon' => 'dashicons-shield', 'type' => 'plugin', 'plugin' => 'sv-guard/sv-guard.php', 'link' => admin_url( 'admin.php?page=sv-guard' ) ),
			array( 'key' => 'feedback', 'name' => __( 'Feedback', 'skillzversity-lms' ), 'desc' => __( 'Floating visitor feedback widget with admin inbox (sv-feedback plugin).', 'skillzversity-lms' ), 'icon' => 'dashicons-feedback', 'type' => 'plugin', 'plugin' => 'sv-feedback/sv-feedback.php', 'link' => admin_url( 'admin.php?page=sv-feedback' ) ),
			array( 'key' => 'woocommerce', 'name' => __( 'WooCommerce', 'skillzversity-lms' ), 'desc' => __( 'Checkout and payments engine for paid courses, bundles and plans. Required.', 'skillzversity-lms' ), 'icon' => 'dashicons-cart', 'type' => 'plugin', 'plugin' => 'woocommerce/woocommerce.php', 'locked' => true, 'link' => admin_url( 'admin.php?page=wc-settings' ) ),
			array( 'key' => 'woo_paystack', 'name' => __( 'WooCommerce Paystack', 'skillzversity-lms' ), 'desc' => __( 'Paystack payment gateway for WooCommerce checkout.', 'skillzversity-lms' ), 'icon' => 'dashicons-money-alt', 'type' => 'plugin', 'plugin' => 'woo-paystack/woo-paystack.php', 'link' => admin_url( 'admin.php?page=wc-settings&tab=checkout' ) ),
			array( 'key' => 'wordfence', 'name' => __( 'Wordfence', 'skillzversity-lms' ), 'desc' => __( 'Web application firewall and malware scanning.', 'skillzversity-lms' ), 'icon' => 'dashicons-shield-alt', 'type' => 'plugin', 'plugin' => 'wordfence/wordfence.php', 'link' => admin_url( 'admin.php?page=Wordfence' ) ),
		);
	}

	public static function addon_state( $addon ) {
		if ( 'core' === $addon['type'] ) {
			return true;
		}
		if ( 'plugin' === $addon['type'] ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
			return is_plugin_active( $addon['plugin'] );
		}
		return SV_Replica_Core::addon_enabled( $addon['key'] );
	}

	public static function page_addons() {
		$search = '<div class="sv-rp__search"><input type="search" id="svr-addon-search" placeholder="' . esc_attr__( 'Search addons…', 'skillzversity-lms' ) . '"></div>';
		SV_Replica_Core::page_open( __( 'Addons', 'skillzversity-lms' ), $search );
		$catalogue = self::addon_catalogue();
		$active = array();
		$available = array();
		foreach ( $catalogue as $addon ) {
			if ( 'plugin' === $addon['type'] ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
				if ( ! file_exists( WP_PLUGIN_DIR . '/' . $addon['plugin'] ) ) {
					continue; // Not installed: omit rather than fake a card.
				}
			}
			if ( self::addon_state( $addon ) ) {
				$active[] = $addon;
			} else {
				$available[] = $addon;
			}
		}
		self::addon_section( __( 'Active', 'skillzversity-lms' ), $active );
		self::addon_section( __( 'Available', 'skillzversity-lms' ), $available );
		echo '<p class="sv-rp__muted" id="svr-addon-noresults" hidden>' . esc_html__( 'No addons match your search.', 'skillzversity-lms' ) . '</p>';
		SV_Replica_Core::page_close();
	}

	private static function addon_section( $title, $addons ) {
		echo '<h2 class="sv-rp__section-title">' . esc_html( $title ) . '</h2>';
		if ( ! $addons ) {
			echo '<p class="sv-rp__muted">' . esc_html__( 'Nothing here right now.', 'skillzversity-lms' ) . '</p>';
			return;
		}
		echo '<div class="sv-rp__addon-grid">';
		foreach ( $addons as $addon ) {
			$on = self::addon_state( $addon );
			echo '<div class="sv-rp__addon" data-addon-card data-name="' . esc_attr( strtolower( $addon['name'] . ' ' . $addon['desc'] ) ) . '">';
			echo '<div class="sv-rp__addon-icon"><span class="dashicons ' . esc_attr( $addon['icon'] ) . '" aria-hidden="true"></span></div>';
			echo '<div class="sv-rp__addon-main"><h3>' . esc_html( $addon['name'] ) . '</h3><p>' . esc_html( $addon['desc'] ) . '</p>';
			echo '<div class="sv-rp__addon-foot">';
			if ( 'core' === $addon['type'] ) {
				echo SV_Replica_Core::badge( __( 'Always on', 'skillzversity-lms' ), 'blue' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			} elseif ( ! empty( $addon['locked'] ) ) {
				echo SV_Replica_Core::badge( __( 'Required', 'skillzversity-lms' ), 'blue' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			} else {
				echo '<label class="sv-rp__toggle"><input type="checkbox" class="svr-addon-toggle" data-addon="' . esc_attr( $addon['key'] ) . '" value="1"' . checked( $on, true, false ) . '><span class="sv-rp__toggle-ui"></span></label>';
				echo '<span class="sv-rp__addon-state">' . esc_html( $on ? __( 'Active', 'skillzversity-lms' ) : __( 'Inactive', 'skillzversity-lms' ) ) . '</span>';
			}
			if ( ! empty( $addon['link'] ) ) {
				echo '<a class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" href="' . esc_url( $addon['link'] ) . '">' . esc_html__( 'Settings', 'skillzversity-lms' ) . '</a>';
			}
			echo '</div></div></div>';
		}
		echo '</div>';
	}

	public static function ajax_addon_toggle() {
		SV_Replica_Core::check_ajax( 'manage_options' );
		$key = isset( $_POST['addon'] ) ? sanitize_key( wp_unslash( $_POST['addon'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$enabled = ! empty( $_POST['enabled'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$addon = null;
		foreach ( self::addon_catalogue() as $candidate ) {
			if ( $candidate['key'] === $key ) {
				$addon = $candidate;
				break;
			}
		}
		if ( ! $addon || 'core' === $addon['type'] ) {
			SV_Replica_Core::json_err( __( 'Unknown addon.', 'skillzversity-lms' ) );
		}
		if ( ! empty( $addon['locked'] ) ) {
			SV_Replica_Core::json_err( __( 'WooCommerce is required for course payments and cannot be disabled here.', 'skillzversity-lms' ) );
		}
		if ( 'plugin' === $addon['type'] ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
			if ( ! current_user_can( 'activate_plugins' ) ) {
				SV_Replica_Core::json_err( __( 'You do not have permission to activate or deactivate plugins.', 'skillzversity-lms' ), 403 );
			}
			$basename = $addon['plugin'];
			if ( ! file_exists( WP_PLUGIN_DIR . '/' . $basename ) ) {
				SV_Replica_Core::json_err( __( 'That plugin is not installed.', 'skillzversity-lms' ) );
			}
			$was = is_plugin_active( $basename );
			if ( $enabled && ! $was ) {
				$result = activate_plugin( $basename );
				if ( is_wp_error( $result ) ) {
					SV_Replica_Core::json_err( sprintf( __( 'Could not activate %1$s: %2$s', 'skillzversity-lms' ), $addon['name'], $result->get_error_message() ) );
				}
			} elseif ( ! $enabled && $was ) {
				deactivate_plugins( $basename );
			}
			$now = is_plugin_active( $basename );
			if ( $now !== $enabled ) {
				SV_Replica_Core::json_err( sprintf( __( '%s did not change state. Check the Plugins screen for errors.', 'skillzversity-lms' ), $addon['name'] ) );
			}
			// Keep the replica addon registry in sync where a key exists.
			if ( array_key_exists( $key, SV_Replica_Core::addon_defaults() ) ) {
				SV_Replica_Core::set_addon( $key, $enabled );
			} else {
				SV_Replica_Core::log_change( 'addon:' . $key, $was ? 1 : 0, $enabled ? 1 : 0 );
			}
			SV_Replica_Core::json_ok( array( 'enabled' => $enabled ), sprintf( $enabled ? __( '%s activated.', 'skillzversity-lms' ) : __( '%s deactivated.', 'skillzversity-lms' ), $addon['name'] ) );
		}
		SV_Replica_Core::set_addon( $key, $enabled );
		SV_Replica_Core::json_ok( array( 'enabled' => $enabled ), sprintf( $enabled ? __( '%s enabled. Menus and features update immediately.', 'skillzversity-lms' ) : __( '%s disabled. Its menu and features are now hidden.', 'skillzversity-lms' ), $addon['name'] ) );
	}

	// =====================================================================
	// 21. Tools
	// =====================================================================

	public static function page_tools() {
		SV_Replica_Core::page_open( __( 'Tools', 'skillzversity-lms' ) );
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'status'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tabs = array(
			'status'        => __( 'Status', 'skillzversity-lms' ),
			'import-export' => __( 'Import/Export', 'skillzversity-lms' ),
			'pages'         => __( 'Pages', 'skillzversity-lms' ),
			'rest-api'      => __( 'Rest API', 'skillzversity-lms' ),
			'settings-log'  => __( 'Settings Log', 'skillzversity-lms' ),
		);
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'status';
		}
		echo '<div class="sv-rp__subnav">';
		foreach ( $tabs as $slug => $label ) {
			echo '<a href="' . esc_url( admin_url( 'admin.php?page=sv-tools&tab=' . $slug ) ) . '"' . ( $slug === $tab ? ' class="is-active"' : '' ) . '>' . esc_html( $label ) . '</a>';
		}
		echo '</div>';

		$notice = get_transient( 'svr_tools_notice_' . get_current_user_id() );
		if ( $notice ) {
			delete_transient( 'svr_tools_notice_' . get_current_user_id() );
			echo '<div class="sv-rp__notice sv-rp__notice--' . esc_attr( $notice['type'] ?? 'info' ) . '">' . wp_kses_post( $notice['msg'] ?? '' ) . '</div>';
		}

		switch ( $tab ) {
			case 'import-export':
				self::tools_import_export();
				break;
			case 'pages':
				self::tools_pages();
				break;
			case 'rest-api':
				self::tools_rest_api();
				break;
			case 'settings-log':
				self::tools_settings_log();
				break;
			default:
				self::tools_status();
		}
		SV_Replica_Core::page_close();
	}

	private static function tick( $ok, $warn = false ) {
		if ( $ok ) {
			return '<span class="dashicons dashicons-yes-alt sv-rp__tick" aria-hidden="true"></span>';
		}
		return '<span class="dashicons dashicons-' . ( $warn ? 'warning sv-rp__warn' : 'dismiss sv-rp__cross' ) . '" aria-hidden="true"></span>';
	}

	private static function tools_status() {
		global $wpdb, $wp_version;
		$theme = wp_get_theme();
		$rows = array();
		$rows[] = array( __( 'WordPress version', 'skillzversity-lms' ), $wp_version, version_compare( $wp_version, '6.0', '>=' ) );
		$rows[] = array( __( 'PHP version', 'skillzversity-lms' ), PHP_VERSION, version_compare( PHP_VERSION, '8.0', '>=' ) );
		$rows[] = array( __( 'MySQL version', 'skillzversity-lms' ), (string) $wpdb->db_version(), true );
		$rows[] = array( __( 'Server', 'skillzversity-lms' ), isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '—', true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$rows[] = array( __( 'Active theme', 'skillzversity-lms' ), $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' ), true );
		$rows[] = array( __( 'Skillzversity LMS version', 'skillzversity-lms' ), defined( 'SV_LMS_VERSION' ) ? SV_LMS_VERSION . ' (replica ' . SV_Replica_Core::VERSION . ')' : '—', true );
		$rows[] = array( __( 'PHP memory limit', 'skillzversity-lms' ), (string) ini_get( 'memory_limit' ), true );
		$rows[] = array( __( 'Upload limit', 'skillzversity-lms' ), size_format( wp_max_upload_size() ), true );
		$rows[] = array( __( 'Max execution time', 'skillzversity-lms' ), ini_get( 'max_execution_time' ) . 's', true );
		$rows[] = array( __( 'WooCommerce', 'skillzversity-lms' ), class_exists( 'WooCommerce' ) ? __( 'Active', 'skillzversity-lms' ) . ' ' . WC()->version : __( 'Not active — paid courses cannot be sold', 'skillzversity-lms' ), class_exists( 'WooCommerce' ) );
		$cron_disabled = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		$next_cron = wp_next_scheduled( 'wp_version_check' );
		$rows[] = array( __( 'WP-Cron', 'skillzversity-lms' ), $cron_disabled ? __( 'Disabled (DISABLE_WP_CRON) — confirm a server cron hits wp-cron.php', 'skillzversity-lms' ) : ( $next_cron ? sprintf( __( 'Healthy — next run %s', 'skillzversity-lms' ), SV_Replica_Core::date_fmt( gmdate( 'Y-m-d H:i:s', $next_cron ) ) ) : __( 'No events scheduled', 'skillzversity-lms' ) ), ! $cron_disabled );

		SV_Replica_Core::card_open( __( 'System status', 'skillzversity-lms' ) );
		SV_Replica_Core::table_open( array(
			'',
			__( 'Check', 'skillzversity-lms' ),
			__( 'Value', 'skillzversity-lms' ),
		), '', 'desc', false );
		foreach ( $rows as $row ) {
			echo '<tr><td>' . self::tick( $row[2] ) . '</td><td>' . esc_html( $row[0] ) . '</td><td>' . esc_html( $row[1] ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		SV_Replica_Core::table_close();
		SV_Replica_Core::card_close();

		SV_Replica_Core::card_open( __( 'LMS data', 'skillzversity-lms' ) );
		$counts = array(
			__( 'Courses', 'skillzversity-lms' ) => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'sv_course'" ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			__( 'Lessons', 'skillzversity-lms' ) => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'sv_lesson'" ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			__( 'Quizzes', 'skillzversity-lms' ) => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'sv_quiz'" ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			__( 'Bundles', 'skillzversity-lms' ) => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'sv_bundle'" ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		);
		foreach ( array( 'enrollments' => __( 'Enrollments', 'skillzversity-lms' ), 'progress' => __( 'Progress records', 'skillzversity-lms' ), 'quiz_attempts' => __( 'Quiz attempts', 'skillzversity-lms' ), 'certificates' => __( 'Certificates', 'skillzversity-lms' ), 'qa' => __( 'Q&A entries', 'skillzversity-lms' ), 'live_sessions' => __( 'Live sessions', 'skillzversity-lms' ), 'subscriptions' => __( 'Subscription passes', 'skillzversity-lms' ), 'api_keys' => __( 'API keys', 'skillzversity-lms' ), 'settings_log' => __( 'Settings log entries', 'skillzversity-lms' ) ) as $table => $label ) {
			$t = SV_DB::table( $table );
			$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) === $t; // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$counts[ $label ] = $exists ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t}" ) : '—'; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		}
		SV_Replica_Core::table_open( array(
			__( 'Data', 'skillzversity-lms' ),
			__( 'Records', 'skillzversity-lms' ),
		), '', 'desc', false );
		foreach ( $counts as $label => $count ) {
			echo '<tr><td>' . esc_html( $label ) . '</td><td>' . esc_html( is_int( $count ) ? number_format_i18n( $count ) : $count ) . '</td></tr>';
		}
		SV_Replica_Core::table_close();
		SV_Replica_Core::card_close();

		SV_Replica_Core::card_open( __( 'Active plugins', 'skillzversity-lms' ) );
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$active = get_option( 'active_plugins', array() );
		$all = get_plugins();
		SV_Replica_Core::table_open( array(
			'',
			__( 'Plugin', 'skillzversity-lms' ),
			__( 'Version', 'skillzversity-lms' ),
		), '', 'desc', false );
		foreach ( (array) $active as $basename ) {
			$info = $all[ $basename ] ?? array( 'Name' => $basename, 'Version' => '' );
			echo '<tr><td>' . self::tick( true ) . '</td><td>' . esc_html( $info['Name'] ) . '</td><td>' . esc_html( $info['Version'] ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		SV_Replica_Core::table_close();
		echo '<p class="sv-rp__muted">' . esc_html( sprintf( __( '%d active plugins.', 'skillzversity-lms' ), count( (array) $active ) ) ) . '</p>';
		SV_Replica_Core::card_close();
	}

	// ---- Import / Export -------------------------------------------------

	private static function tools_import_export() {
		SV_Replica_Core::card_open( __( 'Export', 'skillzversity-lms' ) );
		echo '<p class="sv-rp__muted">' . esc_html__( 'Download a portable JSON (or ZIP) backup of LMS content. Course exports include lessons, quizzes, curriculum, categories, tags and course settings.', 'skillzversity-lms' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'svr_export' );
		echo '<input type="hidden" name="action" value="svr_export">';
		$opts = array(
			'courses'  => __( 'Courses (lessons, quizzes, curriculum, categories, tags)', 'skillzversity-lms' ),
			'bundles'  => __( 'Bundles', 'skillzversity-lms' ),
			'settings' => __( 'Settings', 'skillzversity-lms' ),
			'coupons'  => __( 'Coupons', 'skillzversity-lms' ),
		);
		foreach ( $opts as $key => $label ) {
			echo '<label class="sv-rp__check"><input type="checkbox" name="export[]" value="' . esc_attr( $key ) . '" checked> ' . esc_html( $label ) . '</label>';
		}
		SV_Replica_Core::field_row( __( 'Format', 'skillzversity-lms' ), '', '<select class="sv-rp__select" name="format"><option value="json">JSON</option><option value="zip">ZIP</option></select>' );
		echo '<div class="sv-rp__form-actions"><button type="submit" class="sv-rp__btn sv-rp__btn--primary">' . esc_html__( 'Export', 'skillzversity-lms' ) . '</button></div></form>';
		SV_Replica_Core::card_close();

		SV_Replica_Core::card_open( __( 'Import', 'skillzversity-lms' ) );
		echo '<p class="sv-rp__muted">' . esc_html__( 'Import a Skillzversity LMS export (JSON or ZIP). Imported courses arrive as drafts unless you overwrite existing courses by slug.', 'skillzversity-lms' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" enctype="multipart/form-data">';
		wp_nonce_field( 'svr_import' );
		echo '<input type="hidden" name="action" value="svr_import">';
		echo '<div class="sv-rp__dropzone" id="svr-import-dropzone" tabindex="0"><span class="dashicons dashicons-upload" aria-hidden="true"></span><p>' . esc_html__( 'Drag & drop your export file here, or', 'skillzversity-lms' ) . '</p><label class="sv-rp__btn sv-rp__btn--outline" for="svr-import-file">' . esc_html__( 'Browse File', 'skillzversity-lms' ) . '</label><input type="file" id="svr-import-file" name="import_file" accept=".json,.zip,application/json,application/zip" hidden><p class="sv-rp__muted" id="svr-import-filename"></p></div>';
		echo '<label class="sv-rp__check"><input type="checkbox" name="overwrite" value="1"> ' . esc_html__( 'Overwrite existing courses/bundles/coupons with the same slug/code', 'skillzversity-lms' ) . '</label>';
		echo '<label class="sv-rp__check"><input type="checkbox" name="import_media" value="1" checked> ' . esc_html__( 'Keep media URLs as-is (do not download attachments)', 'skillzversity-lms' ) . '</label>';
		echo '<div class="sv-rp__form-actions"><button type="submit" class="sv-rp__btn sv-rp__btn--primary" id="svr-import-submit" disabled>' . esc_html__( 'Import', 'skillzversity-lms' ) . '</button></div></form>';
		SV_Replica_Core::card_close();
	}

	public static function build_export( $include ) {
		$export = array(
			'sv_export_version' => 2,
			'exported_at'       => current_time( 'mysql' ),
			'source'            => home_url( '/' ),
			'lms_version'       => defined( 'SV_LMS_VERSION' ) ? SV_LMS_VERSION : '',
		);
		if ( in_array( 'courses', $include, true ) ) {
			$export['courses'] = array();
			$courses = get_posts( array( 'post_type' => 'sv_course', 'post_status' => array( 'publish', 'draft', 'pending', 'private' ), 'posts_per_page' => -1, 'orderby' => 'title', 'order' => 'ASC' ) );
			foreach ( $courses as $course ) {
				$export['courses'][] = self::export_course( $course->ID );
			}
		}
		if ( in_array( 'bundles', $include, true ) ) {
			$export['bundles'] = array();
			$bundles = get_posts( array( 'post_type' => 'sv_bundle', 'post_status' => array( 'publish', 'draft' ), 'posts_per_page' => -1 ) );
			foreach ( $bundles as $bundle ) {
				$slugs = array();
				foreach ( (array) get_post_meta( $bundle->ID, '_sv_bundle_course_ids', true ) as $cid ) {
					$c = get_post( (int) $cid );
					if ( $c ) {
						$slugs[] = $c->post_name;
					}
				}
				$export['bundles'][] = array(
					'title'       => $bundle->post_title,
					'slug'        => $bundle->post_name,
					'description' => $bundle->post_content,
					'status'      => $bundle->post_status,
					'price'       => (float) get_post_meta( $bundle->ID, '_sv_bundle_price', true ),
					'course_slugs' => $slugs,
				);
			}
		}
		if ( in_array( 'settings', $include, true ) ) {
			$settings = class_exists( 'SV_Settings' ) ? SV_Settings::all() : get_option( 'sv_lms_settings', array() );
			// Never export secrets.
			foreach ( array_keys( (array) $settings ) as $k ) {
				if ( preg_match( '/secret|password|token|api_key/i', (string) $k ) ) {
					unset( $settings[ $k ] );
				}
			}
			$export['settings'] = $settings;
			$export['addons']   = get_option( 'sv_replica_addons', array() );
		}
		if ( in_array( 'coupons', $include, true ) ) {
			$export['coupons'] = array();
			$coupons = get_posts( array( 'post_type' => 'shop_coupon', 'post_status' => array( 'publish', 'draft' ), 'posts_per_page' => -1 ) );
			foreach ( $coupons as $coupon ) {
				$meta = array();
				foreach ( array( 'discount_type', 'coupon_amount', 'expiry_date', 'usage_limit', 'usage_limit_per_user', 'minimum_amount', 'maximum_amount', 'free_shipping', 'individual_use', 'product_ids', 'exclude_product_ids', 'product_categories', 'exclude_product_categories', '_sv_lms_coupon' ) as $mk ) {
					$meta[ $mk ] = get_post_meta( $coupon->ID, $mk, true );
				}
				$export['coupons'][] = array(
					'title'   => $coupon->post_title,
					'code'    => $coupon->post_name,
					'excerpt' => $coupon->post_excerpt,
					'status'  => $coupon->post_status,
					'meta'    => $meta,
				);
			}
		}
		return $export;
	}

	private static function export_course( $course_id ) {
		// Start from the Phase 2 single-course export, then extend it.
		$base = class_exists( 'SV_P2_Tools' ) ? SV_P2_Tools::build_course_export( $course_id ) : null;
		$course = get_post( $course_id );
		if ( ! $base ) {
			$base = array(
				'course'     => array( 'title' => $course->post_title, 'slug' => $course->post_name, 'content' => $course->post_content ),
				'curriculum' => array(),
			);
		}
		$base['course']['status'] = $course->post_status;
		$base['course']['tags']   = wp_get_post_terms( $course_id, 'sv_course_tag', array( 'fields' => 'names' ) );
		$base['course']['thumbnail_url'] = get_the_post_thumbnail_url( $course_id, 'full' ) ?: '';
		// All _sv_ course meta except product linkage (recreated on import).
		$meta = array();
		foreach ( get_post_meta( $course_id ) as $key => $values ) {
			if ( 0 === strpos( $key, '_sv_' ) && ! in_array( $key, array( '_sv_product_id', '_sv_curriculum' ), true ) ) {
				$meta[ $key ] = $values[0];
			}
		}
		$base['course']['meta'] = $meta;
		// Enrich curriculum items with full item meta (drip, assignments, live…).
		$curriculum = SV_CPT::get_curriculum( $course_id );
		foreach ( $curriculum as $ti => $topic ) {
			if ( ! isset( $base['curriculum'][ $ti ] ) ) {
				continue;
			}
			$base['curriculum'][ $ti ]['summary'] = $topic['summary'] ?? '';
			foreach ( $topic['items'] as $ii => $item ) {
				if ( ! isset( $base['curriculum'][ $ti ]['items'][ $ii ] ) ) {
					continue;
				}
				$item_meta = array();
				foreach ( get_post_meta( $item['id'] ) as $key => $values ) {
					if ( 0 === strpos( $key, '_sv_' ) && '_sv_course_id' !== $key ) {
						$item_meta[ $key ] = $values[0];
					}
				}
				$base['curriculum'][ $ti ]['items'][ $ii ]['meta'] = $item_meta;
				$base['curriculum'][ $ti ]['items'][ $ii ]['slug'] = get_post( $item['id'] )->post_name ?? '';
				if ( 'assignment' === $item['type'] || 'live' === $item['type'] ) {
					$post = get_post( $item['id'] );
					$base['curriculum'][ $ti ]['items'][ $ii ]['type']    = $item['type'];
					$base['curriculum'][ $ti ]['items'][ $ii ]['title']   = $post->post_title;
					$base['curriculum'][ $ti ]['items'][ $ii ]['content'] = $post->post_content;
				}
			}
		}
		return $base;
	}

	public static function handle_export() {
		if ( ! current_user_can( 'manage_options' ) || ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'svr_export' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			wp_die( esc_html__( 'Security check failed.', 'skillzversity-lms' ) );
		}
		$include = isset( $_POST['export'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['export'] ) ) : array( 'courses' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$include = array_values( array_intersect( $include, array( 'courses', 'bundles', 'settings', 'coupons' ) ) );
		if ( ! $include ) {
			$include = array( 'courses' );
		}
		$format = isset( $_POST['format'] ) ? sanitize_key( wp_unslash( $_POST['format'] ) ) : 'json'; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$export = self::build_export( $include );
		$json = wp_json_encode( $export, JSON_PRETTY_PRINT );
		$stamp = gmdate( 'Ymd-His' );
		SV_Replica_Core::log_change( 'tools:export', '', implode( ',', $include ) . ' (' . $format . ')' );
		if ( 'zip' === $format && class_exists( 'ZipArchive' ) ) {
			$tmp = wp_tempnam( 'sv-export' );
			$zip = new ZipArchive();
			if ( true === $zip->open( $tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
				$zip->addFromString( 'skillzversity-lms-export-' . $stamp . '.json', $json );
				$zip->close();
				nocache_headers();
				header( 'Content-Type: application/zip' );
				header( 'Content-Disposition: attachment; filename="skillzversity-lms-export-' . $stamp . '.zip"' );
				header( 'Content-Length: ' . filesize( $tmp ) );
				readfile( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
				unlink( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				exit;
			}
		}
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="skillzversity-lms-export-' . $stamp . '.json"' );
		echo $json; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	public static function handle_import() {
		if ( ! current_user_can( 'manage_options' ) || ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'svr_import' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			wp_die( esc_html__( 'Security check failed.', 'skillzversity-lms' ) );
		}
		$back = admin_url( 'admin.php?page=sv-tools&tab=import-export' );
		$notice = static function ( $msg, $type = 'success' ) use ( $back ) {
			set_transient( 'svr_tools_notice_' . get_current_user_id(), array( 'type' => $type, 'msg' => $msg ), 5 * MINUTE_IN_SECONDS );
			wp_safe_redirect( $back );
			exit;
		};
		if ( empty( $_FILES['import_file']['tmp_name'] ) || ! is_uploaded_file( $_FILES['import_file']['tmp_name'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			$notice( __( 'No import file uploaded. Choose a JSON or ZIP export file.', 'skillzversity-lms' ), 'error' );
		}
		$tmp = $_FILES['import_file']['tmp_name']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$name = isset( $_FILES['import_file']['name'] ) ? sanitize_file_name( wp_unslash( $_FILES['import_file']['name'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$json = '';
		if ( '.zip' === strtolower( substr( $name, -4 ) ) && class_exists( 'ZipArchive' ) ) {
			$zip = new ZipArchive();
			if ( true === $zip->open( $tmp ) ) {
				for ( $i = 0; $i < $zip->numFiles; $i++ ) {
					$entry = $zip->getNameIndex( $i );
					if ( '.json' === strtolower( substr( $entry, -5 ) ) ) {
						$json = (string) $zip->getFromIndex( $i );
						break;
					}
				}
				$zip->close();
			}
		} else {
			$json = (string) file_get_contents( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		}
		$data = json_decode( $json, true );
		if ( ! is_array( $data ) ) {
			$notice( __( 'That file is not a valid Skillzversity LMS export (JSON could not be read).', 'skillzversity-lms' ), 'error' );
		}
		$overwrite = ! empty( $_POST['overwrite'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$summary = self::import_data( $data, $overwrite );
		SV_Replica_Core::log_change( 'tools:import', '', wp_json_encode( $summary ) );
		$notice( sprintf(
			/* translators: 1: courses created, 2: courses updated, 3: bundles, 4: coupons, 5: errors */
			__( 'Import complete: %1$d course(s) created, %2$d updated, %3$d bundle(s), %4$d coupon(s).%5$s', 'skillzversity-lms' ),
			$summary['courses_created'],
			$summary['courses_updated'],
			$summary['bundles'],
			$summary['coupons'],
			$summary['errors'] ? ' ' . sprintf( __( 'Errors: %s', 'skillzversity-lms' ), implode( '; ', $summary['errors'] ) ) : ''
		), $summary['errors'] ? 'info' : 'success' );
	}

	public static function import_data( $data, $overwrite = false ) {
		$summary = array( 'courses_created' => 0, 'courses_updated' => 0, 'bundles' => 0, 'coupons' => 0, 'settings' => 0, 'errors' => array() );
		$slug_to_id = array();

		// Single-course Phase 2 export shape.
		if ( isset( $data['course'] ) && ! isset( $data['courses'] ) ) {
			$data['courses'] = array( $data );
		}

		foreach ( (array) ( $data['courses'] ?? array() ) as $course_data ) {
			$result = self::import_course( $course_data, $overwrite );
			if ( is_wp_error( $result ) ) {
				$summary['errors'][] = $result->get_error_message();
				continue;
			}
			$slug_to_id[ $course_data['course']['slug'] ?? '' ] = $result['id'];
			if ( $result['updated'] ) {
				$summary['courses_updated']++;
			} else {
				$summary['courses_created']++;
			}
		}

		foreach ( (array) ( $data['bundles'] ?? array() ) as $bundle_data ) {
			$course_ids = array();
			foreach ( (array) ( $bundle_data['course_slugs'] ?? array() ) as $slug ) {
				if ( isset( $slug_to_id[ $slug ] ) ) {
					$course_ids[] = $slug_to_id[ $slug ];
				} else {
					$found = get_page_by_path( $slug, OBJECT, 'sv_course' );
					if ( $found ) {
						$course_ids[] = $found->ID;
					}
				}
			}
			if ( ! $course_ids ) {
				$summary['errors'][] = sprintf( __( 'Bundle "%s" skipped: none of its courses were found.', 'skillzversity-lms' ), $bundle_data['title'] ?? '' );
				continue;
			}
			$existing = $overwrite && ! empty( $bundle_data['slug'] ) ? get_page_by_path( $bundle_data['slug'], OBJECT, 'sv_bundle' ) : null;
			$bundle_id = class_exists( 'SV_P2_Commerce' ) ? SV_P2_Commerce::save_bundle( array(
				'bundle_id'   => $existing ? $existing->ID : 0,
				'name'        => $bundle_data['title'] ?? '',
				'description' => $bundle_data['description'] ?? '',
				'course_ids'  => $course_ids,
				'price'       => (float) ( $bundle_data['price'] ?? 0 ),
			) ) : new WP_Error( 'svr_no_commerce', __( 'Bundle importer unavailable.', 'skillzversity-lms' ) );
			if ( is_wp_error( $bundle_id ) ) {
				$summary['errors'][] = $bundle_id->get_error_message();
			} else {
				$summary['bundles']++;
			}
		}

		foreach ( (array) ( $data['coupons'] ?? array() ) as $coupon_data ) {
			$code = sanitize_title( $coupon_data['code'] ?? ( $coupon_data['title'] ?? '' ) );
			if ( '' === $code ) {
				continue;
			}
			$existing = get_page_by_path( $code, OBJECT, 'shop_coupon' );
			if ( $existing && ! $overwrite ) {
				continue;
			}
			$post = array(
				'post_type'    => 'shop_coupon',
				'post_status'  => in_array( $coupon_data['status'] ?? 'publish', array( 'publish', 'draft' ), true ) ? $coupon_data['status'] : 'publish',
				'post_title'   => sanitize_text_field( $coupon_data['title'] ?? $code ),
				'post_name'    => $code,
				'post_excerpt' => sanitize_textarea_field( $coupon_data['excerpt'] ?? '' ),
			);
			if ( $existing ) {
				$post['ID'] = $existing->ID;
				$id = wp_update_post( $post, true );
			} else {
				$id = wp_insert_post( $post, true );
			}
			if ( is_wp_error( $id ) ) {
				$summary['errors'][] = $id->get_error_message();
				continue;
			}
			foreach ( (array) ( $coupon_data['meta'] ?? array() ) as $mk => $mv ) {
				update_post_meta( $id, sanitize_key( $mk ), is_array( $mv ) ? array_map( 'sanitize_text_field', $mv ) : sanitize_text_field( (string) $mv ) );
			}
			update_post_meta( $id, '_sv_lms_coupon', 1 );
			$summary['coupons']++;
		}

		if ( ! empty( $data['settings'] ) && is_array( $data['settings'] ) && class_exists( 'SV_Settings' ) ) {
			$old = SV_Settings::all();
			$new = $old;
			foreach ( $data['settings'] as $k => $v ) {
				if ( preg_match( '/secret|password|token|api_key/i', (string) $k ) ) {
					continue;
				}
				$new[ sanitize_key( $k ) ] = $v;
			}
			SV_Settings::store( $new, $old );
			$summary['settings'] = 1;
		}
		if ( ! empty( $data['addons'] ) && is_array( $data['addons'] ) ) {
			foreach ( $data['addons'] as $k => $v ) {
				if ( array_key_exists( sanitize_key( $k ), SV_Replica_Core::addon_defaults() ) ) {
					SV_Replica_Core::set_addon( sanitize_key( $k ), ! empty( $v ) );
				}
			}
		}
		return $summary;
	}

	private static function import_course( $data, $overwrite ) {
		if ( ! is_array( $data ) || empty( $data['course']['title'] ) ) {
			return new WP_Error( 'svr_bad_import', __( 'Invalid course entry in import file.', 'skillzversity-lms' ) );
		}
		$c = $data['course'];
		$existing = null;
		if ( $overwrite && ! empty( $c['slug'] ) ) {
			$existing = get_page_by_path( sanitize_title( $c['slug'] ), OBJECT, 'sv_course' );
		}
		if ( ! $existing && class_exists( 'SV_P2_Tools' ) && empty( $c['meta'] ) ) {
			// Plain Phase 2 export: reuse its importer, then apply status/tags.
			$id = SV_P2_Tools::import_course_data( $data );
			if ( is_wp_error( $id ) ) {
				return $id;
			}
			return array( 'id' => (int) $id, 'updated' => false );
		}
		$post = array(
			'post_type'    => 'sv_course',
			'post_status'  => $existing ? $existing->post_status : 'draft',
			'post_title'   => sanitize_text_field( $c['title'] ),
			'post_content' => wp_kses_post( $c['content'] ?? '' ),
			'post_excerpt' => sanitize_textarea_field( $c['excerpt'] ?? '' ),
			'post_author'  => get_current_user_id(),
		);
		if ( ! empty( $c['slug'] ) ) {
			$post['post_name'] = sanitize_title( $c['slug'] );
		}
		if ( $existing ) {
			$post['ID'] = $existing->ID;
			$course_id = wp_update_post( $post, true );
			// Remove old curriculum items; fresh ones are created below.
			foreach ( SV_CPT::course_item_ids( $course_id ) as $old_item ) {
				wp_trash_post( $old_item );
			}
		} else {
			$course_id = wp_insert_post( $post, true );
		}
		if ( is_wp_error( $course_id ) ) {
			return $course_id;
		}
		$course_id = (int) $course_id;

		// Course meta: explicit meta bag wins, with Phase 2 fields as fallback.
		$meta = isset( $c['meta'] ) && is_array( $c['meta'] ) ? $c['meta'] : array();
		$meta['_sv_price_type'] = $meta['_sv_price_type'] ?? ( $c['price_type'] ?? 'free' );
		$meta['_sv_level'] = $meta['_sv_level'] ?? ( $c['level'] ?? 'beginner' );
		$meta['_sv_short_desc'] = $meta['_sv_short_desc'] ?? ( $c['short_desc'] ?? '' );
		$meta['_sv_what_you_learn'] = $meta['_sv_what_you_learn'] ?? ( $c['what_you_learn'] ?? '' );
		foreach ( $meta as $key => $value ) {
			$key = sanitize_key( $key );
			if ( 0 !== strpos( $key, '_sv_' ) || in_array( $key, array( '_sv_product_id', '_sv_curriculum', '_sv_instructor_id', '_sv_prerequisites' ), true ) ) {
				continue; // Prerequisites remapped by slug below when present.
			}
			update_post_meta( $course_id, $key, is_array( $value ) ? $value : sanitize_textarea_field( (string) $value ) );
		}
		update_post_meta( $course_id, '_sv_instructor_id', get_current_user_id() );
		if ( isset( $c['prerequisite_slugs'] ) && is_array( $c['prerequisite_slugs'] ) ) {
			$ids = array();
			foreach ( $c['prerequisite_slugs'] as $slug ) {
				$found = get_page_by_path( sanitize_title( $slug ), OBJECT, 'sv_course' );
				if ( $found ) {
					$ids[] = $found->ID;
				}
			}
			update_post_meta( $course_id, '_sv_prerequisites', $ids );
		}

		foreach ( array( 'categories' => 'sv_course_category', 'tags' => 'sv_course_tag' ) as $field => $taxonomy ) {
			if ( empty( $c[ $field ] ) || ! taxonomy_exists( $taxonomy ) ) {
				continue;
			}
			$term_ids = array();
			foreach ( (array) $c[ $field ] as $name ) {
				$name = sanitize_text_field( $name );
				if ( '' === $name ) {
					continue;
				}
				$term = term_exists( $name, $taxonomy );
				if ( ! $term ) {
					$term = wp_insert_term( $name, $taxonomy );
				}
				if ( ! is_wp_error( $term ) ) {
					$term_ids[] = (int) ( is_array( $term ) ? $term['term_id'] : $term );
				}
			}
			if ( $term_ids ) {
				wp_set_post_terms( $course_id, $term_ids, $taxonomy );
			}
		}

		$curriculum = array();
		foreach ( (array) ( $data['curriculum'] ?? array() ) as $topic ) {
			$items = array();
			foreach ( (array) ( $topic['items'] ?? array() ) as $item ) {
				$type = sanitize_key( $item['type'] ?? 'lesson' );
				$type = in_array( $type, array( 'lesson', 'quiz', 'assignment', 'live' ), true ) ? $type : 'lesson';
				$post_type = 'quiz' === $type ? 'sv_quiz' : 'sv_lesson';
				$item_id = wp_insert_post( array(
					'post_type'    => $post_type,
					'post_status'  => 'publish',
					'post_title'   => sanitize_text_field( $item['title'] ?? '' ),
					'post_content' => wp_kses_post( $item['content'] ?? '' ),
					'post_author'  => get_current_user_id(),
				), true );
				if ( is_wp_error( $item_id ) ) {
					continue;
				}
				$item_id = (int) $item_id;
				if ( 'quiz' === $type ) {
					update_post_meta( $item_id, '_sv_pass_percent', max( 1, min( 100, absint( $item['pass_percent'] ?? 70 ) ) ) );
					$questions = is_array( $item['questions'] ?? null ) ? $item['questions'] : array();
					if ( class_exists( 'SV_Replica_Quiz' ) && method_exists( 'SV_Replica_Quiz', 'sanitize_questions' ) ) {
						$questions = SV_Replica_Quiz::sanitize_questions( $questions );
					} elseif ( method_exists( 'SV_CPT', 'sanitize_questions' ) ) {
						$questions = SV_CPT::sanitize_questions( $questions );
					}
					update_post_meta( $item_id, '_sv_questions', wp_json_encode( $questions ) );
				} else {
					update_post_meta( $item_id, '_sv_lesson_type', sanitize_key( $item['lesson_type'] ?? ( 'assignment' === $type ? 'assignment' : 'video' ) ) );
					if ( isset( $item['video_url'] ) ) {
						update_post_meta( $item_id, '_sv_video_url', esc_url_raw( $item['video_url'] ) );
					}
					if ( isset( $item['duration'] ) ) {
						update_post_meta( $item_id, '_sv_duration', absint( $item['duration'] ) );
					}
				}
				foreach ( (array) ( $item['meta'] ?? array() ) as $mk => $mv ) {
					$mk = sanitize_key( $mk );
					if ( 0 === strpos( $mk, '_sv_' ) && '_sv_course_id' !== $mk && '_sv_questions' !== $mk ) {
						update_post_meta( $item_id, $mk, is_array( $mv ) ? $mv : sanitize_textarea_field( (string) $mv ) );
					}
				}
				update_post_meta( $item_id, '_sv_course_id', $course_id );
				$items[] = array( 'type' => $type, 'id' => $item_id );
			}
			$curriculum[] = array(
				'id'      => wp_generate_uuid4(),
				'title'   => sanitize_text_field( $topic['title'] ?? '' ),
				'summary' => sanitize_textarea_field( $topic['summary'] ?? '' ),
				'items'   => $items,
			);
		}
		SV_CPT::save_curriculum( $course_id, $curriculum );
		return array( 'id' => $course_id, 'updated' => (bool) $existing );
	}

	// ---- Pages -----------------------------------------------------------

	public static function required_pages() {
		return array(
			array( 'key' => 'dashboard_page', 'label' => __( 'Dashboard', 'skillzversity-lms' ), 'slug' => 'dashboard', 'title' => __( 'My Dashboard', 'skillzversity-lms' ), 'content' => '[sv_dashboard]' ),
			array( 'key' => 'courses_page', 'label' => __( 'Courses', 'skillzversity-lms' ), 'slug' => 'courses', 'title' => __( 'Courses', 'skillzversity-lms' ), 'content' => '[sv_courses]' ),
			array( 'key' => 'login_page', 'label' => __( 'Login', 'skillzversity-lms' ), 'slug' => 'login', 'title' => __( 'Log In', 'skillzversity-lms' ), 'content' => '[sv_social_buttons]', 'template' => 'page-templates/template-auth.php' ),
			array( 'key' => 'registration_page', 'label' => __( 'Register', 'skillzversity-lms' ), 'slug' => 'student-registration', 'title' => __( 'Student Registration', 'skillzversity-lms' ), 'content' => '[sv_social_buttons]', 'template' => 'page-templates/template-auth.php' ),
			array( 'key' => 'instructor_registration_page', 'label' => __( 'Instructor Registration', 'skillzversity-lms' ), 'slug' => 'instructor-registration', 'title' => __( 'Instructor Registration', 'skillzversity-lms' ), 'content' => '[sv_instructor_apply]' ),
			array( 'key' => 'cert_verification_page', 'label' => __( 'Certificate Verification', 'skillzversity-lms' ), 'slug' => 'certificate-verification', 'title' => __( 'Certificate Verification', 'skillzversity-lms' ), 'content' => '[sv_certificate_verify]' ),
			array( 'key' => 'pricing_page', 'label' => __( 'Pricing', 'skillzversity-lms' ), 'slug' => 'membership-pricing', 'title' => __( 'Pricing', 'skillzversity-lms' ), 'content' => '[sv_bundles]' ),
			array( 'key' => 'calendar_page', 'label' => __( 'My Calendar', 'skillzversity-lms' ), 'slug' => 'my-calendar', 'title' => __( 'My Calendar', 'skillzversity-lms' ), 'content' => '[sv_calendar]' ),
		);
	}

	private static function page_assignment( $def ) {
		$id = (int) SV_Replica_Core::settings_get( $def['key'], 0 );
		$page = $id ? get_post( $id ) : null;
		if ( $page && 'page' === $page->post_type && 'trash' !== $page->post_status ) {
			return $page;
		}
		$by_slug = get_page_by_path( $def['slug'] );
		return $by_slug && 'trash' !== $by_slug->post_status ? $by_slug : null;
	}

	private static function tools_pages() {
		SV_Replica_Core::card_open( __( 'Required pages', 'skillzversity-lms' ) );
		echo '<p class="sv-rp__muted">' . esc_html__( 'Assign the WordPress page for each LMS screen. Create builds a page with the right shortcode; Regenerate resets an existing page\'s content to the LMS shortcode.', 'skillzversity-lms' ) . '</p>';
		$pages = get_pages( array( 'post_status' => array( 'publish', 'draft', 'private' ) ) );
		SV_Replica_Core::table_open( array(
			__( 'Page', 'skillzversity-lms' ),
			__( 'Assigned page', 'skillzversity-lms' ),
			__( 'Status', 'skillzversity-lms' ),
			__( 'Action', 'skillzversity-lms' ),
		), '', 'desc', false );
		foreach ( self::required_pages() as $def ) {
			$assigned = self::page_assignment( $def );
			$assigned_id = $assigned ? $assigned->ID : 0;
			$has_shortcode = $assigned && false !== strpos( (string) $assigned->post_content, trim( $def['content'], '[]' ) );
			echo '<tr><td><div class="sv-rp__row-title"><span>' . esc_html( $def['label'] ) . '</span></div><div class="sv-rp__meta-line">' . esc_html( $def['content'] ) . ' · /' . esc_html( $def['slug'] ) . '/</div></td>';
			echo '<td><select class="sv-rp__select svr-page-assign" data-key="' . esc_attr( $def['key'] ) . '"><option value="0">' . esc_html__( '— Not assigned —', 'skillzversity-lms' ) . '</option>';
			foreach ( $pages as $p ) {
				echo '<option value="' . esc_attr( $p->ID ) . '"' . selected( $assigned_id, $p->ID, false ) . '>' . esc_html( $p->post_title ) . ' (/' . esc_html( $p->post_name ) . '/)</option>';
			}
			echo '</select></td>';
			echo '<td>' . ( $assigned ? SV_Replica_Core::badge( __( 'Exists', 'skillzversity-lms' ), 'green' ) : SV_Replica_Core::badge( __( 'Missing', 'skillzversity-lms' ), 'red' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			if ( $assigned && ! $has_shortcode && empty( $def['template'] ) ) {
				echo ' ' . SV_Replica_Core::badge( __( 'Shortcode missing', 'skillzversity-lms' ), 'amber' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
			echo '</td><td>';
			if ( $assigned ) {
				echo '<a class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" href="' . esc_url( get_permalink( $assigned ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'View', 'skillzversity-lms' ) . '</a> ';
				echo '<button type="button" class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm svr-page-create" data-key="' . esc_attr( $def['key'] ) . '" data-mode="regenerate">' . esc_html__( 'Regenerate', 'skillzversity-lms' ) . '</button>';
			} else {
				echo '<button type="button" class="sv-rp__btn sv-rp__btn--primary sv-rp__btn--sm svr-page-create" data-key="' . esc_attr( $def['key'] ) . '" data-mode="create">' . esc_html__( 'Create', 'skillzversity-lms' ) . '</button>';
			}
			echo '</td></tr>';
		}
		SV_Replica_Core::table_close();
		echo '<div class="sv-rp__form-actions"><button type="button" class="sv-rp__btn sv-rp__btn--primary" id="svr-pages-save">' . esc_html__( 'Save Assignments', 'skillzversity-lms' ) . '</button></div>';
		SV_Replica_Core::card_close();
	}

	private static function save_page_assignments( $assignments ) {
		if ( class_exists( 'SV_Settings' ) ) {
			$old = SV_Settings::all();
			$new = $old;
			foreach ( $assignments as $key => $id ) {
				$new[ sanitize_key( $key ) ] = absint( $id );
			}
			SV_Settings::store( $new, $old );
		} else {
			$all = get_option( 'sv_lms_settings', array() );
			foreach ( $assignments as $key => $id ) {
				$all[ sanitize_key( $key ) ] = absint( $id );
			}
			update_option( 'sv_lms_settings', $all );
		}
	}

	public static function ajax_pages_save() {
		SV_Replica_Core::check_ajax( 'manage_options' );
		$raw = isset( $_POST['assignments'] ) ? (array) wp_unslash( $_POST['assignments'] ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$allowed = array();
		foreach ( self::required_pages() as $def ) {
			$allowed[] = $def['key'];
		}
		$assignments = array();
		foreach ( $raw as $key => $id ) {
			$key = sanitize_key( $key );
			if ( in_array( $key, $allowed, true ) ) {
				$assignments[ $key ] = absint( $id );
			}
		}
		self::save_page_assignments( $assignments );
		SV_Replica_Core::json_ok( array( 'reload' => true ), __( 'Page assignments saved.', 'skillzversity-lms' ) );
	}

	public static function ajax_page_create() {
		SV_Replica_Core::check_ajax( 'manage_options' );
		$key = isset( $_POST['key'] ) ? sanitize_key( wp_unslash( $_POST['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$mode = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : 'create'; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$def = null;
		foreach ( self::required_pages() as $candidate ) {
			if ( $candidate['key'] === $key ) {
				$def = $candidate;
				break;
			}
		}
		if ( ! $def ) {
			SV_Replica_Core::json_err( __( 'Unknown page.', 'skillzversity-lms' ) );
		}
		$existing = self::page_assignment( $def );
		if ( $existing && 'regenerate' === $mode ) {
			$result = wp_update_post( array(
				'ID'           => $existing->ID,
				'post_content' => $def['content'],
				'post_status'  => 'publish',
			), true );
			if ( is_wp_error( $result ) ) {
				SV_Replica_Core::json_err( $result->get_error_message() );
			}
			$page_id = $existing->ID;
		} elseif ( $existing ) {
			$page_id = $existing->ID;
		} else {
			$page_id = wp_insert_post( array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => $def['title'],
				'post_name'    => $def['slug'],
				'post_content' => $def['content'],
				'post_author'  => get_current_user_id(),
			), true );
			if ( is_wp_error( $page_id ) ) {
				SV_Replica_Core::json_err( $page_id->get_error_message() );
			}
		}
		if ( ! empty( $def['template'] ) && file_exists( get_template_directory() . '/' . $def['template'] ) ) {
			update_post_meta( $page_id, '_wp_page_template', $def['template'] );
		}
		self::save_page_assignments( array( $def['key'] => $page_id ) );
		SV_Replica_Core::log_change( 'tools:page_' . $mode, '', $def['key'] . '=' . $page_id );
		SV_Replica_Core::json_ok( array( 'reload' => true, 'page_id' => $page_id ), 'regenerate' === $mode ? __( 'Page regenerated with the LMS shortcode.', 'skillzversity-lms' ) : __( 'Page created and assigned.', 'skillzversity-lms' ) );
	}

	// ---- REST API --------------------------------------------------------

	private static function tools_rest_api() {
		if ( ! SV_Replica_Core::addon_enabled( 'rest_api' ) ) {
			echo '<div class="sv-rp__notice sv-rp__notice--error">' . esc_html__( 'The Rest API addon is disabled — API keys will not authenticate until it is enabled under Addons.', 'skillzversity-lms' ) . '</div>';
		}
		echo '<p class="sv-rp__muted">' . esc_html__( 'Keys authenticate against the sv-lms/v1 REST API. Send X-SV-API-Key and X-SV-API-Secret headers (or HTTP Basic auth with key:secret). Secrets are stored hashed and shown only once.', 'skillzversity-lms' ) . '</p>';
		echo '<div class="sv-rp__form-actions"><button type="button" class="sv-rp__btn sv-rp__btn--primary" data-svr-open-modal="svr-api-key-modal">' . esc_html__( 'Add New', 'skillzversity-lms' ) . '</button></div>';

		global $wpdb;
		$table = SV_DB::table( 'api_keys' );
		$keys = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY created_at DESC" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		SV_Replica_Core::table_open( array(
			__( 'User', 'skillzversity-lms' ),
			__( 'API Key', 'skillzversity-lms' ),
			__( 'Permission', 'skillzversity-lms' ),
			__( 'Created', 'skillzversity-lms' ),
			__( 'Last Used', 'skillzversity-lms' ),
			__( 'Action', 'skillzversity-lms' ),
		), '', 'desc', false );
		if ( ! $keys ) {
			echo '<tr><td colspan="6">' . esc_html__( 'No record available.', 'skillzversity-lms' ) . '</td></tr>';
		}
		foreach ( (array) $keys as $row ) {
			$user = get_userdata( $row->user_id );
			echo '<tr><td>' . ( $user ? esc_html( $user->display_name ) . '<div class="sv-rp__meta-line">' . esc_html( $user->user_email ) . '</div>' : esc_html__( 'Deleted user', 'skillzversity-lms' ) ) . '</td>';
			echo '<td><code>' . esc_html( $row->api_key ) . '</code>' . ( $row->label ? '<div class="sv-rp__meta-line">' . esc_html( $row->label ) . '</div>' : '' ) . '</td>';
			echo '<td>' . esc_html( self::permission_label( $row->permission ) ) . '</td>';
			echo '<td>' . esc_html( SV_Replica_Core::date_fmt( $row->created_at ) ) . '</td>';
			echo '<td>' . esc_html( $row->last_used_at ? SV_Replica_Core::date_fmt( $row->last_used_at ) : '—' ) . '</td>';
			echo '<td>';
			if ( ! empty( $row->revoked ) ) {
				echo SV_Replica_Core::badge( __( 'Revoked', 'skillzversity-lms' ), 'red' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			} else {
				echo '<button type="button" class="sv-rp__btn sv-rp__btn--danger sv-rp__btn--sm" data-svr-action="svr_api_key_revoke" data-id="' . esc_attr( $row->id ) . '" data-confirm="' . esc_attr__( 'Revoke this API key? Apps using it will stop working immediately.', 'skillzversity-lms' ) . '" data-reload="1">' . esc_html__( 'Revoke', 'skillzversity-lms' ) . '</button>';
			}
			echo '</td></tr>';
		}
		SV_Replica_Core::table_close();

		// Generate modal.
		echo '<div class="sv-rp__modal-backdrop" id="svr-api-key-modal" hidden><div class="sv-rp__modal" role="dialog" aria-modal="true"><h3>' . esc_html__( 'Generate API', 'skillzversity-lms' ) . '</h3>';
		$users = get_users( array( 'number' => 200, 'orderby' => 'display_name' ) );
		$user_select = '<select class="sv-rp__select" id="svr-api-user">';
		foreach ( $users as $u ) {
			$user_select .= '<option value="' . esc_attr( $u->ID ) . '"' . selected( get_current_user_id(), $u->ID, false ) . '>' . esc_html( $u->display_name . ' (' . $u->user_email . ')' ) . '</option>';
		}
		$user_select .= '</select>';
		SV_Replica_Core::field_row( __( 'User', 'skillzversity-lms' ), __( 'API requests run as this user; their capabilities still apply.', 'skillzversity-lms' ), $user_select );
		SV_Replica_Core::field_row( __( 'Label', 'skillzversity-lms' ), __( 'Optional name, e.g. "Mobile app".', 'skillzversity-lms' ), '<input type="text" class="sv-rp__input" id="svr-api-label">' );
		$perms = '<div class="sv-rp__radios">';
		foreach ( array( 'read' => __( 'Read', 'skillzversity-lms' ), 'write' => __( 'Write', 'skillzversity-lms' ), 'readwrite' => __( 'Read & Write', 'skillzversity-lms' ) ) as $v => $label ) {
			$perms .= '<label class="sv-rp__radio"><input type="radio" name="svr-api-permission" value="' . esc_attr( $v ) . '"' . checked( 'read', $v, false ) . '><span><strong>' . esc_html( $label ) . '</strong></span></label>';
		}
		$perms .= '</div>';
		SV_Replica_Core::field_row( __( 'Permission', 'skillzversity-lms' ), '', $perms );
		echo '<div id="svr-api-generated" hidden></div>';
		echo '<div class="sv-rp__modal-actions"><button type="button" class="sv-rp__btn sv-rp__btn--outline" data-svr-close-modal="svr-api-key-modal">' . esc_html__( 'Cancel', 'skillzversity-lms' ) . '</button><button type="button" class="sv-rp__btn sv-rp__btn--primary" id="svr-api-generate">' . esc_html__( 'Generate Key', 'skillzversity-lms' ) . '</button></div>';
		echo '</div></div>';
	}

	private static function permission_label( $permission ) {
		$map = array(
			'read'      => __( 'Read', 'skillzversity-lms' ),
			'write'     => __( 'Write', 'skillzversity-lms' ),
			'readwrite' => __( 'Read & Write', 'skillzversity-lms' ),
		);
		return $map[ $permission ] ?? $permission;
	}

	public static function ajax_api_key_generate() {
		SV_Replica_Core::check_ajax( 'manage_options' );
		$user_id = isset( $_POST['user_id'] ) ? absint( $_POST['user_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$permission = isset( $_POST['permission'] ) ? sanitize_key( wp_unslash( $_POST['permission'] ) ) : 'read'; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$label = isset( $_POST['label'] ) ? sanitize_text_field( wp_unslash( $_POST['label'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! get_userdata( $user_id ) ) {
			SV_Replica_Core::json_err( __( 'Choose a valid user.', 'skillzversity-lms' ) );
		}
		if ( ! in_array( $permission, array( 'read', 'write', 'readwrite' ), true ) ) {
			$permission = 'read';
		}
		global $wpdb;
		$table = SV_DB::table( 'api_keys' );
		do {
			$api_key = 'sv_' . wp_generate_password( 24, false );
			$exists = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE api_key = %s", $api_key ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		} while ( $exists );
		$secret = wp_generate_password( 40, false );
		$ok = $wpdb->insert( $table, array(
			'user_id'     => $user_id,
			'label'       => $label,
			'api_key'     => $api_key,
			'secret_hash' => wp_hash_password( $secret ),
			'permission'  => $permission,
			'created_at'  => current_time( 'mysql' ),
			'revoked'     => 0,
		), array( '%d', '%s', '%s', '%s', '%s', '%s', '%d' ) );
		if ( false === $ok ) {
			SV_Replica_Core::json_err( __( 'Could not create the API key. Please try again.', 'skillzversity-lms' ) );
		}
		SV_Replica_Core::log_change( 'api_key:generate', '', $api_key . ' (' . $permission . ', user ' . $user_id . ')' );
		SV_Replica_Core::json_ok( array(
			'api_key'    => $api_key,
			'secret'     => $secret,
			'permission' => $permission,
		), __( 'API key generated. Copy the secret now — it is shown only once.', 'skillzversity-lms' ) );
	}

	public static function ajax_api_key_revoke() {
		SV_Replica_Core::check_ajax( 'manage_options' );
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		global $wpdb;
		$table = SV_DB::table( 'api_keys' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		if ( ! $row ) {
			SV_Replica_Core::json_err( __( 'API key not found.', 'skillzversity-lms' ) );
		}
		$wpdb->update( $table, array( 'revoked' => 1 ), array( 'id' => $id ), array( '%d' ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		SV_Replica_Core::log_change( 'api_key:revoke', $row->api_key, 'revoked' );
		SV_Replica_Core::json_ok( array( 'reload' => true ), __( 'API key revoked.', 'skillzversity-lms' ) );
	}

	/** determine_current_user: API key auth for REST requests. */
	public static function rest_authenticate( $user_id ) {
		if ( $user_id ) {
			return $user_id; // Already authenticated (cookie etc.).
		}
		$api_key = isset( $_SERVER['HTTP_X_SV_API_KEY'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_SV_API_KEY'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$secret  = isset( $_SERVER['HTTP_X_SV_API_SECRET'] ) ? (string) wp_unslash( $_SERVER['HTTP_X_SV_API_SECRET'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( '' === $api_key && isset( $_SERVER['PHP_AUTH_USER'] ) ) {
			$api_key = sanitize_text_field( wp_unslash( $_SERVER['PHP_AUTH_USER'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			$secret  = isset( $_SERVER['PHP_AUTH_PW'] ) ? (string) wp_unslash( $_SERVER['PHP_AUTH_PW'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		}
		if ( '' === $api_key ) {
			return $user_id; // No API headers: short-circuit fast.
		}
		if ( ! SV_Replica_Core::addon_enabled( 'rest_api' ) ) {
			return $user_id;
		}
		global $wpdb;
		$table = SV_DB::table( 'api_keys' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE api_key = %s AND revoked = 0", $api_key ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		if ( ! $row || '' === $secret || ! wp_check_password( $secret, $row->secret_hash ) ) {
			return $user_id;
		}
		self::$api_key_row = $row;
		// Throttle last-used writes to once a minute per key.
		if ( empty( $row->last_used_at ) || strtotime( $row->last_used_at ) < time() - 60 ) {
			$wpdb->update( $table, array( 'last_used_at' => current_time( 'mysql' ) ), array( 'id' => $row->id ), array( '%s' ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		return (int) $row->user_id;
	}

	/** rest_pre_dispatch: enforce key permission on sv-lms/v1 routes. */
	public static function rest_permission_gate( $result, $server, $request ) {
		if ( null !== $result || ! self::$api_key_row ) {
			return $result;
		}
		$route = $request ? (string) $request->get_route() : '';
		if ( 0 !== strpos( $route, '/sv-lms/v1' ) ) {
			return $result;
		}
		$method = $request ? strtoupper( (string) $request->get_method() ) : 'GET';
		$is_read = in_array( $method, array( 'GET', 'HEAD' ), true );
		$permission = self::$api_key_row->permission;
		$allowed = ( 'readwrite' === $permission ) || ( 'read' === $permission && $is_read ) || ( 'write' === $permission && ! $is_read );
		if ( ! $allowed ) {
			return new WP_Error( 'svr_api_permission', sprintf( __( 'This API key has %1$s permission and cannot make %2$s requests.', 'skillzversity-lms' ), self::permission_label( $permission ), $method ), array( 'status' => 403 ) );
		}
		return $result;
	}

	// ---- Settings Log ------------------------------------------------------

	private static function tools_settings_log() {
		global $wpdb;
		$table = SV_DB::table( 'settings_log' );
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$page = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$per_page = 20;
		$where = '';
		$args = array();
		if ( '' !== $search ) {
			$where = 'WHERE setting_key LIKE %s';
			$args[] = '%' . $wpdb->esc_like( $search ) . '%';
		}
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} {$where}", $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		$offset = ( $page - 1 ) * $per_page;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} {$where} ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d", array_merge( $args, array( $per_page, $offset ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery

		echo '<form method="get"><input type="hidden" name="page" value="sv-tools"><input type="hidden" name="tab" value="settings-log">';
		SV_Replica_Core::toolbar( array(
			'search'             => $search,
			'search_placeholder' => __( 'Search by setting key…', 'skillzversity-lms' ),
		) );
		echo '</form>';
		SV_Replica_Core::table_open( array(
			__( 'Date', 'skillzversity-lms' ),
			__( 'User', 'skillzversity-lms' ),
			__( 'Setting', 'skillzversity-lms' ),
			__( 'Old value', 'skillzversity-lms' ),
			__( 'New value', 'skillzversity-lms' ),
		), '', 'desc', false );
		if ( ! $rows ) {
			echo '<tr><td colspan="5">' . esc_html__( 'No settings changes recorded yet.', 'skillzversity-lms' ) . '</td></tr>';
		}
		$user_ids = array_unique( array_map( static function ( $r ) { return (int) $r->user_id; }, (array) $rows ) );
		$users = array();
		if ( $user_ids ) {
			foreach ( get_users( array( 'include' => $user_ids ) ) as $u ) {
				$users[ $u->ID ] = $u->display_name;
			}
		}
		foreach ( (array) $rows as $row ) {
			echo '<tr><td>' . esc_html( SV_Replica_Core::date_fmt( $row->created_at ) ) . '</td>';
			echo '<td>' . esc_html( $users[ $row->user_id ] ?? ( $row->user_id ? '#' . $row->user_id : __( 'System', 'skillzversity-lms' ) ) ) . '</td>';
			echo '<td><code>' . esc_html( $row->setting_key ) . '</code></td>';
			echo '<td>' . esc_html( self::log_value( $row->old_value ) ) . '</td>';
			echo '<td>' . esc_html( self::log_value( $row->new_value ) ) . '</td></tr>';
		}
		SV_Replica_Core::table_close();
		SV_Replica_Core::pagination( $total, $per_page, $page );
	}

	private static function log_value( $value ) {
		$value = (string) $value;
		if ( strlen( $value ) > 120 ) {
			return substr( $value, 0, 117 ) . '…';
		}
		return '' === $value ? '—' : $value;
	}

	// =====================================================================
	// 22. What's New
	// =====================================================================

	public static function page_whats_new() {
		SV_Replica_Core::page_open( __( "What's New", 'skillzversity-lms' ) );
		echo '<div class="sv-rp__notice sv-rp__notice--info">' . esc_html( sprintf( __( 'You are using Skillzversity LMS v%s', 'skillzversity-lms' ), SV_Replica_Core::VERSION ) ) . ' — <a href="' . esc_url( admin_url( 'admin.php?page=sv-tools&tab=status' ) ) . '">' . esc_html__( 'Check system status', 'skillzversity-lms' ) . '</a></div>';
		echo '<div class="sv-rp__hero"><h2>' . esc_html__( "What's New in Skillzversity LMS", 'skillzversity-lms' ) . '</h2><p>' . esc_html__( 'A complete Tutor-style admin, rebuilt for Skillzversity — faster, fully owned, and subscription-free.', 'skillzversity-lms' ) . '</p></div>';

		$sections = array(
			array(
				'version' => '2.0.0 — Admin Replica',
				'items'   => array(
					array( 'New', __( 'Full Tutor-style admin: Courses with a 3-step builder (Basics, Curriculum, Additional), Categories, Tags, Orders, Subscriptions, Coupons, Students, Announcements, Assignments, Quiz Attempts, Q&A, Enrollment, Reports, Gradebook, Instructors and Withdraw Requests.', 'skillzversity-lms' ) ),
					array( 'New', __( 'Google Classroom, Zoom and Google Meet integrations with encrypted credentials, real connection tests, and one-click meeting creation for live lessons.', 'skillzversity-lms' ) ),
					array( 'New', __( 'Addons screen: enable or disable LMS modules and sv-* plugins from one place; menus and features follow immediately.', 'skillzversity-lms' ) ),
					array( 'New', __( 'Tools: system status, import/export of courses, bundles, settings and coupons, required-pages manager, REST API keys with read/write permissions, and a settings change log.', 'skillzversity-lms' ) ),
					array( 'New', __( 'Frontend parity: course prerequisites with enrollment gating, intro videos, course gifting, per-course purchase options (one-time, subscription, membership), spotlight player mode, and a student calendar.', 'skillzversity-lms' ) ),
					array( 'Update', __( 'Settings rebuilt in the Tutor layout with per-tab saving, reset, and a full audit log of every change.', 'skillzversity-lms' ) ),
				),
			),
			array(
				'version' => 'Phase 2 — Tutor Pro parity',
				'items'   => array(
					array( 'New', __( 'Orders, subscriptions and membership plans, coupons, announcements, assignments with grading, quiz attempt reviews, Q&A moderation, reports and gradebook.', 'skillzversity-lms' ) ),
					array( 'New', __( 'Instructors: applications, commissions, earnings and withdraw requests; multi-instructor courses.', 'skillzversity-lms' ) ),
					array( 'New', __( 'Live sessions with reminders, content drip, waitlists and enrollment caps, reviews, notifications and PDF invoices.', 'skillzversity-lms' ) ),
					array( 'Update', __( 'Tutor history migration: orders, quiz attempts, Q&A, earnings and withdraw requests carried over from Tutor LMS.', 'skillzversity-lms' ) ),
				),
			),
			array(
				'version' => 'Plugin overhaul — 9 custom sv-* plugins',
				'items'   => array(
					array( 'New', __( 'sv-seo, sv-analytics, sv-mailer, sv-guard, sv-essentials, sv-feedback, sv-backup, sv-newsletter and sv-community-lite replace ~500 MB of third-party plugins with under 1 MB of owned code.', 'skillzversity-lms' ) ),
					array( 'Update', __( 'GA4 double-tracking fixed; 1,114 newsletter subscribers and 699 community activity rows imported; autoload trimmed from 342 KB to 251 KB.', 'skillzversity-lms' ) ),
					array( 'Fix', __( 'Course price display cleaned up everywhere (single current price + struck-through regular price), category chips capped, and level labels humanized.', 'skillzversity-lms' ) ),
				),
			),
			array(
				'version' => '1.0.0 — Phase 1 launch',
				'items'   => array(
					array( 'New', __( 'Custom LMS plugin + theme replacing Tutor LMS Pro: 26 courses, 641 lessons, 24 quizzes and 840 enrollments migrated with certificates.', 'skillzversity-lms' ) ),
					array( 'New', __( 'AI features on the Gemini free tier: course outlines, quiz generation, summaries and the student AI tutor — no monthly subscriptions.', 'skillzversity-lms' ) ),
					array( 'New', __( 'Google and Facebook social login, official brand assets, and a fast student player (~0.53s TTFB on staging).', 'skillzversity-lms' ) ),
					array( 'Fix', __( 'Security hardening: a backdoor plugin found on the live site was quarantined, damaged plugins reinstalled, and WordPress salts rotated.', 'skillzversity-lms' ) ),
				),
			),
		);
		foreach ( $sections as $section ) {
			SV_Replica_Core::card_open( $section['version'] );
			echo '<ul class="sv-rp__changelog">';
			foreach ( $section['items'] as $item ) {
				$tone = 'New' === $item[0] ? 'green' : ( 'Fix' === $item[0] ? 'amber' : 'blue' );
				echo '<li>' . SV_Replica_Core::badge( $item[0] . ':', $tone ) . ' ' . esc_html( $item[1] ) . '</li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
			echo '</ul>';
			SV_Replica_Core::card_close();
		}
		echo '<p class="sv-rp__muted">' . esc_html__( 'Need a hand? Check Tools → Status for a system health snapshot, or reach out through your usual Skillzversity support channel.', 'skillzversity-lms' ) . '</p>';
		SV_Replica_Core::page_close();
	}
}
