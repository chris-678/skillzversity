<?php
/**
 * Skillzversity LMS — Tutor-style admin replica: core.
 *
 * Menu (Tutor order), old-slug redirects, shared UI helpers, DB additions,
 * settings-change audit log, addon registry state, asset loading.
 * Segment screens live in sibling class-sv-replica-*.php files.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_Replica_Core {

	const NONCE   = 'sv_replica_nonce';
	const VERSION = '2.0.0';

	/** Replica page slug => [menu label, capability, asset bundle]. */
	public static function pages() {
		return array(
			'sv-courses'          => array( __( 'Courses', 'skillzversity-lms' ), 'sv_manage_courses', 'builder' ),
			'sv-orders'           => array( __( 'Orders', 'skillzversity-lms' ), 'manage_options', 'commerce' ),
			'sv-subscriptions'    => array( __( 'Subscriptions', 'skillzversity-lms' ), 'manage_options', 'commerce' ),
			'sv-coupons'          => array( __( 'Coupons', 'skillzversity-lms' ), 'manage_options', 'commerce' ),
			'sv-students'         => array( __( 'Students', 'skillzversity-lms' ), 'sv_manage_enrollments', 'learning' ),
			'sv-announcements'    => array( __( 'Announcements', 'skillzversity-lms' ), 'sv_manage_courses', 'learning' ),
			'sv-assignments'      => array( __( 'Assignments', 'skillzversity-lms' ), 'sv_manage_courses', 'learning' ),
			'sv-quiz-attempts'    => array( __( 'Quiz Attempts', 'skillzversity-lms' ), 'sv_manage_courses', 'learning' ),
			'sv-qa'               => array( __( 'Q&A', 'skillzversity-lms' ), 'sv_manage_courses', 'learning' ),
			'sv-enrollment'       => array( __( 'Enrollment', 'skillzversity-lms' ), 'sv_manage_enrollments', 'learning' ),
			'sv-reports'          => array( __( 'Reports', 'skillzversity-lms' ), 'sv_view_financial_reports', 'reports' ),
			'sv-gradebook'        => array( __( 'Gradebook', 'skillzversity-lms' ), 'sv_view_learning_reports', 'reports' ),
			'sv-instructors'      => array( __( 'Instructors', 'skillzversity-lms' ), 'manage_options', 'reports' ),
			'sv-withdrawals'      => array( __( 'Withdraw Requests', 'skillzversity-lms' ), 'manage_options', 'reports' ),
			'sv-google-classroom' => array( __( 'Google Classroom', 'skillzversity-lms' ), 'manage_options', 'platform' ),
			'sv-zoom'             => array( __( 'Zoom', 'skillzversity-lms' ), 'manage_options', 'platform' ),
			'sv-google-meet'      => array( __( 'Google Meet', 'skillzversity-lms' ), 'manage_options', 'platform' ),
			'sv-addons'           => array( __( 'Addons', 'skillzversity-lms' ), 'manage_options', 'platform' ),
			'sv-tools'            => array( __( 'Tools', 'skillzversity-lms' ), 'manage_options', 'platform' ),
			'sv-whats-new'        => array( __( "What's New", 'skillzversity-lms' ), 'sv_manage_courses', 'platform' ),
		);
	}

	public static function register() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 999 );
		add_action( 'init', array( __CLASS__, 'maybe_install' ), 5 );
		add_action( 'admin_init', array( __CLASS__, 'maybe_install' ) );
		add_action( 'admin_init', array( __CLASS__, 'redirects' ), 1 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'update_option_sv_lms_settings', array( __CLASS__, 'log_settings_change' ), 10, 2 );
		add_filter( 'option_sv_lms_settings', array( __CLASS__, 'notif_matrix_defaults' ), 5 );
		add_action( 'sv_enrollment_status_changed', array( __CLASS__, 'grant_pass_on_approval' ), 10, 4 );
		add_filter( 'submenu_file', array( __CLASS__, 'highlight_taxonomy_menu' ) );
		// Segment modules register their own hooks.
		$modules = array(
			'SV_Replica_Quiz', 'SV_Replica_Courses', 'SV_Replica_Taxonomy', 'SV_Replica_Commerce',
			'SV_Replica_Students', 'SV_Replica_Learning', 'SV_Replica_Reports', 'SV_Replica_Gradebook',
			'SV_Replica_Instructors', 'SV_Replica_Integrations', 'SV_Replica_Tools', 'SV_Replica_Frontend',
		);
		foreach ( $modules as $class ) {
			if ( class_exists( $class ) && method_exists( $class, 'register' ) ) {
				$class::register();
			}
		}
	}

	// ---------------------------------------------------------------------
	// Menu
	// ---------------------------------------------------------------------

	public static function menu() {
		$parent = 'skillzversity-lms';

		// Remove every legacy submenu; the replica rebuilds the full order.
		$legacy = array(
			'skillzversity-lms', 'edit.php?post_type=sv_course', 'edit.php?post_type=sv_lesson',
			'edit.php?post_type=sv_quiz', 'edit-tags.php?taxonomy=sv_course_category&post_type=sv_course',
			'sv-enrollments', 'sv-attempts', 'sv-certificates', 'sv-migration',
			'sv-p2-categories', 'sv-p2-tags', 'sv-p2-orders', 'sv-p2-coupons', 'sv-p2-bundles',
			'sv-p2-reports', 'sv-p2-gradebook', 'sv-p2-tools', 'sv-p2-addons', 'sv-p2-applications',
			'sv-p2-earnings', 'sv-p2-students', 'sv-p2-enrollments',
			'sv-p2-plans', 'sv-p2-subscriptions', 'sv-p2a-history', 'sv-p2-history',
			'sv-p2-announcements', 'sv-p2-grading', 'sv-p2-attempts', 'sv-p2-qa',
			'sv-p2-reviews', 'sv-p2-live', 'sv-social-auth', 'sv-settings',
		);
		foreach ( $legacy as $slug ) {
			remove_submenu_page( $parent, $slug );
		}

		$pages = self::pages();
		$add   = function ( $slug ) use ( $parent, $pages ) {
			list( $label, $cap ) = $pages[ $slug ];
			$menu_label = $label;
			if ( $slug === 'sv-orders' ) {
				$count = self::orders_attention_count();
				if ( $count > 0 ) {
					$menu_label .= ' <span class="awaiting-mod count-' . $count . '"><span class="pending-count">' . number_format_i18n( $count ) . '</span></span>';
				}
			}
			if ( $slug === 'sv-whats-new' ) {
				$menu_label .= ' <span class="awaiting-mod count-1"><span class="pending-count">1</span></span>';
			}
			add_submenu_page( $parent, $label, $menu_label, $cap, $slug, array( __CLASS__, 'render_page' ) );
		};

		$add( 'sv-courses' );
		add_submenu_page( $parent, __( 'Categories', 'skillzversity-lms' ), __( 'Categories', 'skillzversity-lms' ), 'sv_manage_courses', 'edit-tags.php?taxonomy=sv_course_category&post_type=sv_course' );
		add_submenu_page( $parent, __( 'Tags', 'skillzversity-lms' ), __( 'Tags', 'skillzversity-lms' ), 'sv_manage_courses', 'edit-tags.php?taxonomy=sv_course_tag&post_type=sv_course' );
		self::menu_separator( $parent, 'sv-sep-1' );
		foreach ( array( 'sv-orders', 'sv-subscriptions', 'sv-coupons', 'sv-students', 'sv-announcements', 'sv-assignments', 'sv-quiz-attempts', 'sv-qa', 'sv-enrollment', 'sv-reports', 'sv-gradebook', 'sv-instructors', 'sv-withdrawals' ) as $slug ) {
			if ( $slug === 'sv-qa' && ! self::addon_enabled( 'qa' ) ) {
				continue;
			}
			if ( $slug === 'sv-assignments' && ! self::addon_enabled( 'assignments' ) ) {
				continue;
			}
			if ( $slug === 'sv-gradebook' && ! self::addon_enabled( 'gradebook' ) ) {
				continue;
			}
			if ( $slug === 'sv-google-classroom' && ! self::addon_enabled( 'google_classroom' ) ) {
				continue;
			}
			$add( $slug );
		}
		self::menu_separator( $parent, 'sv-sep-2' );
		foreach ( array( 'sv-google-classroom', 'sv-zoom', 'sv-google-meet', 'sv-addons', 'sv-tools' ) as $slug ) {
			if ( $slug === 'sv-google-classroom' && ! self::addon_enabled( 'google_classroom' ) ) {
				continue;
			}
			if ( $slug === 'sv-zoom' && ! self::addon_enabled( 'zoom' ) ) {
				continue;
			}
			if ( $slug === 'sv-google-meet' && ! self::addon_enabled( 'google_meet' ) ) {
				continue;
			}
			$add( $slug );
		}
		// Settings is owned by the unified Settings screen (slug sv-settings).
		// It was removed above and is re-added here at the Tutor position
		// (same slug + callback, so its enqueue hook is unchanged).
		$settings_cb = ( class_exists( 'SV_Settings_Render' ) && method_exists( 'SV_Settings_Render', 'page' ) )
			? array( 'SV_Settings_Render', 'page' )
			: array( __CLASS__, 'render_page' );
		add_submenu_page( $parent, __( 'Settings', 'skillzversity-lms' ), __( 'Settings', 'skillzversity-lms' ), 'manage_options', 'sv-settings', $settings_cb );
		$add( 'sv-whats-new' );

		// Hidden builder page (full-screen).
		add_submenu_page( null, __( 'Course Builder', 'skillzversity-lms' ), __( 'Course Builder', 'skillzversity-lms' ), 'sv_manage_courses', 'sv-course-builder', array( __CLASS__, 'render_page' ) );
	}

	private static function menu_separator( $parent, $id ) {
		global $submenu;
		if ( ! isset( $submenu[ $parent ] ) ) {
			$submenu[ $parent ] = array();
		}
		$submenu[ $parent ][] = array( '', 'read', $id, '', 'wp-menu-separator' );
	}

	public static function highlight_taxonomy_menu( $submenu_file ) {
		global $pagenow;
		if ( $pagenow === 'edit-tags.php' && isset( $_GET['taxonomy'] ) && in_array( sanitize_key( wp_unslash( $_GET['taxonomy'] ) ), array( 'sv_course_category', 'sv_course_tag' ), true ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return 'edit-tags.php?taxonomy=' . sanitize_key( wp_unslash( $_GET['taxonomy'] ) ) . '&post_type=sv_course'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
		return $submenu_file;
	}

	/** Orders needing attention (pending/on-hold/processing with LMS products). */
	public static function orders_attention_count() {
		$cached = get_transient( 'sv_replica_orders_attention' );
		if ( $cached !== false ) {
			return (int) $cached;
		}
		$count = 0;
		if ( function_exists( 'wc_get_orders' ) ) {
			$orders = wc_get_orders( array(
				'status' => array( 'pending', 'on-hold', 'processing' ),
				'limit'  => -1,
				'return' => 'ids',
			) );
			foreach ( $orders as $oid ) {
				$order = wc_get_order( $oid );
				if ( ! $order ) {
					continue;
				}
				foreach ( $order->get_items() as $item ) {
					$pid = $item->get_product_id();
					if ( get_post_meta( $pid, '_sv_course_id', true ) || get_post_meta( $pid, '_sv_bundle_id', true ) || get_post_meta( $pid, '_sv_plan_id', true ) ) {
						$count++;
						break;
					}
				}
			}
		}
		set_transient( 'sv_replica_orders_attention', $count, 5 * MINUTE_IN_SECONDS );
		return $count;
	}

	// ---------------------------------------------------------------------
	// Routing / redirects
	// ---------------------------------------------------------------------

	public static function render_page() {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$map  = array(
			'sv-courses'          => array( 'SV_Replica_Courses', 'page_courses' ),
			'sv-course-builder'   => array( 'SV_Replica_Courses', 'page_builder' ),
			'sv-orders'           => array( 'SV_Replica_Commerce', 'page_orders' ),
			'sv-subscriptions'    => array( 'SV_Replica_Commerce', 'page_subscriptions' ),
			'sv-coupons'          => array( 'SV_Replica_Commerce', 'page_coupons' ),
			'sv-students'         => array( 'SV_Replica_Students', 'page_students' ),
			'sv-announcements'    => array( 'SV_Replica_Learning', 'page_announcements' ),
			'sv-assignments'      => array( 'SV_Replica_Learning', 'page_assignments' ),
			'sv-quiz-attempts'    => array( 'SV_Replica_Learning', 'page_quiz_attempts' ),
			'sv-qa'               => array( 'SV_Replica_Learning', 'page_qa' ),
			'sv-enrollment'       => array( 'SV_Replica_Learning', 'page_enrollment' ),
			'sv-reports'          => array( 'SV_Replica_Reports', 'page_reports' ),
			'sv-gradebook'        => array( 'SV_Replica_Gradebook', 'page_gradebook' ),
			'sv-instructors'      => array( 'SV_Replica_Instructors', 'page_instructors' ),
			'sv-withdrawals'      => array( 'SV_Replica_Instructors', 'page_withdrawals' ),
			'sv-google-classroom' => array( 'SV_Replica_Integrations', 'page_classroom' ),
			'sv-zoom'             => array( 'SV_Replica_Integrations', 'page_zoom' ),
			'sv-google-meet'      => array( 'SV_Replica_Integrations', 'page_meet' ),
			'sv-addons'           => array( 'SV_Replica_Tools', 'page_addons' ),
			'sv-tools'            => array( 'SV_Replica_Tools', 'page_tools' ),
			'sv-whats-new'        => array( 'SV_Replica_Tools', 'page_whats_new' ),
		);
		if ( isset( $map[ $page ] ) && class_exists( $map[ $page ][0] ) && method_exists( $map[ $page ][0], $map[ $page ][1] ) ) {
			call_user_func( $map[ $page ] );
			return;
		}
		self::page_open( __( 'Skillzversity LMS', 'skillzversity-lms' ) );
		self::empty_state( __( 'This screen is being prepared.', 'skillzversity-lms' ) );
		self::page_close();
	}

	public static function redirects() {
		if ( ! is_admin() || wp_doing_ajax() ) {
			return;
		}
		global $pagenow;
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		$map = array(
			'sv-p2-orders'       => 'sv-orders',
			'sv-p2-coupons'      => 'sv-coupons',
			'sv-p2-students'     => 'sv-students',
			'sv-p2-enrollments'  => 'sv-enrollment',
			'sv-enrollments'     => 'sv-enrollment',
			'sv-p2-reports'      => 'sv-reports',
			'sv-p2-gradebook'    => 'sv-gradebook',
			'sv-p2-tools'        => 'sv-tools',
			'sv-p2-addons'       => 'sv-addons',
			'sv-p2-categories'   => null, // taxonomy screen below
			'sv-p2-tags'         => null,
			'sv-p2-bundles'      => 'sv-courses',
			'sv-p2-applications' => 'sv-instructors',
			'sv-p2-earnings'     => 'sv-instructors',
			'sv-attempts'        => 'sv-quiz-attempts',
			'sv-p2-plans'        => 'sv-subscriptions',
			'sv-p2-subscriptions' => 'sv-subscriptions',
			'sv-p2a-history'     => 'sv-tools',
			'sv-p2-history'      => 'sv-tools',
			'sv-p2-announcements' => 'sv-announcements',
			'sv-p2-grading'      => 'sv-assignments',
			'sv-p2-attempts'     => 'sv-quiz-attempts',
			'sv-p2-qa'           => 'sv-qa',
			'sv-p2-reviews'      => 'sv-reports',
			'sv-p2-live'         => 'sv-courses',
			'sv-social-auth'     => 'sv-settings',
			'sv-certificates'    => 'sv-settings',
			'sv-migration'       => 'sv-tools',
		);
		if ( $page === 'sv-p2-categories' ) {
			wp_safe_redirect( admin_url( 'edit-tags.php?taxonomy=sv_course_category&post_type=sv_course' ) );
			exit;
		}
		if ( $page === 'sv-p2-tags' ) {
			wp_safe_redirect( admin_url( 'edit-tags.php?taxonomy=sv_course_tag&post_type=sv_course' ) );
			exit;
		}
		if ( isset( $map[ $page ] ) && $map[ $page ] ) {
			$args = array( 'page' => $map[ $page ] );
			if ( $page === 'sv-p2-bundles' ) {
				$args['type'] = 'bundles';
			}
			if ( $page === 'sv-p2-applications' ) {
				$args['status'] = 'pending';
			}
			if ( $page === 'sv-certificates' ) {
				$args['tab'] = 'certificate';
			}
			if ( $page === 'sv-migration' || $page === 'sv-p2a-history' || $page === 'sv-p2-history' ) {
				$args['tab'] = 'import-export';
			}
			if ( $page === 'sv-p2-reviews' ) {
				$args['tab'] = 'reviews';
			}
			if ( $page === 'sv-social-auth' ) {
				$args['tab'] = 'authentication';
			}
			wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
			exit;
		}
		// Legacy CPT list screens -> replica Courses.
		if ( $pagenow === 'edit.php' && isset( $_GET['post_type'] ) && in_array( sanitize_key( wp_unslash( $_GET['post_type'] ) ), array( 'sv_course', 'sv_lesson', 'sv_quiz', 'sv_bundle' ), true ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			wp_safe_redirect( admin_url( 'admin.php?page=sv-courses' ) );
			exit;
		}
		// Course edit -> builder.
		if ( $pagenow === 'post.php' && isset( $_GET['action'], $_GET['post'] ) && sanitize_key( wp_unslash( $_GET['action'] ) ) === 'edit' ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$post = get_post( absint( wp_unslash( $_GET['post'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( $post && in_array( $post->post_type, array( 'sv_course', 'sv_bundle' ), true ) ) {
				wp_safe_redirect( admin_url( 'admin.php?page=sv-course-builder&course_id=' . $post->ID ) );
				exit;
			}
			if ( $post && in_array( $post->post_type, array( 'sv_lesson', 'sv_quiz' ), true ) ) {
				$course_id = SV_CPT::item_course_id( $post->ID );
				if ( $course_id ) {
					wp_safe_redirect( admin_url( 'admin.php?page=sv-course-builder&course_id=' . $course_id . '&step=curriculum' ) );
					exit;
				}
			}
		}
		if ( $pagenow === 'post-new.php' && isset( $_GET['post_type'] ) && sanitize_key( wp_unslash( $_GET['post_type'] ) ) === 'sv_course' ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			wp_safe_redirect( admin_url( 'admin.php?page=sv-course-builder' ) );
			exit;
		}
	}

	// ---------------------------------------------------------------------
	// Assets
	// ---------------------------------------------------------------------

	public static function current_page() {
		global $pagenow;
		if ( $pagenow === 'edit-tags.php' && isset( $_GET['taxonomy'] ) && in_array( sanitize_key( wp_unslash( $_GET['taxonomy'] ) ), array( 'sv_course_category', 'sv_course_tag' ), true ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return 'sv-taxonomy';
		}
		return isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	public static function is_replica_screen() {
		$page = self::current_page();
		if ( $page === 'sv-taxonomy' || $page === 'sv-course-builder' ) {
			return true;
		}
		return isset( self::pages()[ $page ] );
	}

	public static function enqueue( $hook ) {
		if ( ! self::is_replica_screen() ) {
			return;
		}
		$ver = SV_LMS_VERSION . '.' . self::VERSION;
		wp_enqueue_style( 'sv-replica', SV_LMS_URL . 'assets/css/sv-replica.css', array(), $ver . '.' . filemtime( SV_LMS_DIR . 'assets/css/sv-replica.css' ) );
		wp_enqueue_script( 'sv-replica', SV_LMS_URL . 'assets/js/sv-replica.js', array(), $ver . '.' . filemtime( SV_LMS_DIR . 'assets/js/sv-replica.js' ), true );
		wp_localize_script( 'sv-replica', 'SVRData', array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( self::NONCE ),
			'i18n'    => array(
				'confirm'      => __( 'Confirm', 'skillzversity-lms' ),
				'cancel'       => __( 'Cancel', 'skillzversity-lms' ),
				'areYouSure'   => __( 'Are you sure?', 'skillzversity-lms' ),
				'failed'       => __( 'Something went wrong. Please try again.', 'skillzversity-lms' ),
				'saved'        => __( 'Saved.', 'skillzversity-lms' ),
				'deleted'      => __( 'Deleted.', 'skillzversity-lms' ),
				'noData'       => __( 'No Data Found.', 'skillzversity-lms' ),
				'selectBulk'   => __( 'Select a bulk action first.', 'skillzversity-lms' ),
				'selectItems'  => __( 'Select at least one item.', 'skillzversity-lms' ),
			),
		) );

		$page   = self::current_page();
		$bundle = '';
		if ( $page === 'sv-course-builder' || $page === 'sv-courses' ) {
			$bundle = 'builder';
		} elseif ( $page === 'sv-taxonomy' ) {
			$bundle = 'commerce';
		} elseif ( isset( self::pages()[ $page ] ) ) {
			$bundle = self::pages()[ $page ][2];
		}
		if ( $bundle ) {
			$css = SV_LMS_DIR . 'assets/css/sv-replica-' . $bundle . '.css';
			$js  = SV_LMS_DIR . 'assets/js/sv-replica-' . $bundle . '.js';
			if ( file_exists( $css ) ) {
				wp_enqueue_style( 'sv-replica-' . $bundle, SV_LMS_URL . 'assets/css/sv-replica-' . $bundle . '.css', array( 'sv-replica' ), $ver . '.' . filemtime( $css ) );
			}
			if ( file_exists( $js ) ) {
				wp_enqueue_script( 'sv-replica-' . $bundle, SV_LMS_URL . 'assets/js/sv-replica-' . $bundle . '.js', array( 'sv-replica' ), $ver . '.' . filemtime( $js ), true );
			}
		}
		if ( $page === 'sv-course-builder' ) {
			wp_enqueue_media();
			wp_enqueue_editor();
		}
	}

	// ---------------------------------------------------------------------
	// Install / DB additions
	// ---------------------------------------------------------------------

	public static function maybe_install() {
		if ( get_option( 'sv_replica_db_version' ) === self::VERSION ) {
			return;
		}
		self::install();
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();

		$qa          = SV_DB::table( 'qa' );
		$enrollments = SV_DB::table( 'enrollments' );
		$attempts    = SV_DB::table( 'quiz_attempts' );
		$api_keys    = SV_DB::table( 'api_keys' );
		$log         = SV_DB::table( 'settings_log' );

		// New columns on existing tables (dbDelta handles additions).
		dbDelta( "CREATE TABLE {$qa} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			lesson_id BIGINT UNSIGNED NOT NULL,
			course_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			user_id BIGINT UNSIGNED NOT NULL,
			parent_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			body LONGTEXT NULL,
			resolved TINYINT(1) NOT NULL DEFAULT 0,
			is_read TINYINT(1) NOT NULL DEFAULT 0,
			is_important TINYINT(1) NOT NULL DEFAULT 0,
			is_archived TINYINT(1) NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at DATETIME NULL,
			PRIMARY KEY (id),
			KEY lesson_parent (lesson_id, parent_id),
			KEY course_id (course_id),
			KEY user_id (user_id),
			KEY parent_id (parent_id)
		) {$charset};" );

		dbDelta( "CREATE TABLE {$enrollments} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT UNSIGNED NOT NULL,
			course_id BIGINT UNSIGNED NOT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'active',
			enrolled_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			completed_at DATETIME NULL,
			source VARCHAR(30) NOT NULL DEFAULT 'manual',
			payment_status VARCHAR(20) NOT NULL DEFAULT '',
			enrolled_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY (id),
			UNIQUE KEY user_course (user_id, course_id),
			KEY course_id (course_id),
			KEY status (status)
		) {$charset};" );

		dbDelta( "CREATE TABLE {$attempts} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT UNSIGNED NOT NULL,
			quiz_id BIGINT UNSIGNED NOT NULL,
			course_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			score_percent DECIMAL(5,2) NOT NULL DEFAULT 0,
			passed TINYINT(1) NOT NULL DEFAULT 0,
			status VARCHAR(30) NOT NULL DEFAULT 'graded',
			answers LONGTEXT NULL,
			feedback TEXT NULL,
			duration_seconds INT UNSIGNED NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			KEY user_quiz (user_id, quiz_id),
			KEY course_id (course_id)
		) {$charset};" );

		dbDelta( "CREATE TABLE {$api_keys} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT UNSIGNED NOT NULL,
			label VARCHAR(120) NOT NULL DEFAULT '',
			api_key VARCHAR(64) NOT NULL,
			secret_hash VARCHAR(255) NOT NULL,
			permission VARCHAR(20) NOT NULL DEFAULT 'read',
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			last_used_at DATETIME NULL,
			revoked TINYINT(1) NOT NULL DEFAULT 0,
			PRIMARY KEY (id),
			UNIQUE KEY api_key (api_key),
			KEY user_id (user_id)
		) {$charset};" );

		dbDelta( "CREATE TABLE {$log} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			setting_key VARCHAR(120) NOT NULL,
			old_value TEXT NULL,
			new_value TEXT NULL,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			KEY setting_key (setting_key),
			KEY created_at (created_at)
		) {$charset};" );

		update_option( 'sv_replica_db_version', self::VERSION );
	}

	// ---------------------------------------------------------------------
	// Settings log
	// ---------------------------------------------------------------------

	public static function log_settings_change( $old, $new ) {
		global $wpdb;
		$table = SV_DB::table( 'settings_log' );
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return;
		}
		$old = is_array( $old ) ? $old : array();
		$new = is_array( $new ) ? $new : array();
		$keys = array_unique( array_merge( array_keys( $old ), array_keys( $new ) ) );
		foreach ( $keys as $key ) {
			$ov = $old[ $key ] ?? null;
			$nv = $new[ $key ] ?? null;
			if ( $ov === $nv ) {
				continue;
			}
			$sensitive = (bool) preg_match( '/secret|password|token|api_key|client_id|app_id/i', (string) $key );
			$wpdb->insert( $table, array(
				'user_id'     => get_current_user_id(),
				'setting_key' => (string) $key,
				'old_value'   => $sensitive ? '••••••' : ( is_scalar( $ov ) ? (string) $ov : wp_json_encode( $ov ) ),
				'new_value'   => $sensitive ? '••••••' : ( is_scalar( $nv ) ? (string) $nv : wp_json_encode( $nv ) ),
				'created_at'  => current_time( 'mysql' ),
			), array( '%d', '%s', '%s', '%s', '%s' ) );
		}
	}

	public static function log_change( $key, $old, $new ) {
		global $wpdb;
		$table = SV_DB::table( 'settings_log' );
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return;
		}
		$wpdb->insert( $table, array(
			'user_id'     => get_current_user_id(),
			'setting_key' => (string) $key,
			'old_value'   => is_scalar( $old ) ? (string) $old : wp_json_encode( $old ),
			'new_value'   => is_scalar( $new ) ? (string) $new : wp_json_encode( $new ),
			'created_at'  => current_time( 'mysql' ),
		), array( '%d', '%s', '%s', '%s', '%s' ) );
	}

	/**
	 * Replica notification events not yet in the Settings matrix defaults:
	 * ensure qa_answered defaults to on-site enabled so Q&A replies notify.
	 */
	public static function notif_matrix_defaults( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		if ( ! isset( $value['notif_matrix'] ) || ! is_array( $value['notif_matrix'] ) ) {
			$value['notif_matrix'] = array();
		}
		if ( ! isset( $value['notif_matrix']['qa_answered'] ) ) {
			$value['notif_matrix']['qa_answered'] = array( 'onsite' => 1, 'push' => 0 );
		}
		return $value;
	}

	/**
	 * Approving a Pending subscription-sourced enrollment grants the pass
	 * (unpaid manual plan enrolments become real subscriptions on approval).
	 */
	public static function grant_pass_on_approval( $user_id, $course_id, $status, $old_status ) {
		if ( $status !== 'active' || ! class_exists( 'SV_P2_Subscriptions' ) ) {
			return;
		}
		$row = SV_Enrollment::get_enrollment( $user_id, $course_id );
		if ( ! $row || ( $row->source ?? '' ) !== 'subscription' ) {
			return;
		}
		if ( SV_P2_Subscriptions::has_access( $user_id, $course_id ) ) {
			return;
		}
		// Find a published plan covering this course.
		$plans = get_posts( array(
			'post_type'      => 'product',
			'post_status'    => 'publish',
			'posts_per_page' => 50,
			'meta_query'     => array( array( 'key' => '_sv_plan_id', 'compare' => 'EXISTS' ) ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			'fields'         => 'ids',
		) );
		foreach ( $plans as $product_id ) {
			$plan_id = (int) get_post_meta( $product_id, '_sv_plan_id', true );
			if ( ! $plan_id ) {
				continue;
			}
			$all_access = get_post_meta( $plan_id, '_sv_plan_all_access', true );
			$courses    = array_map( 'absint', (array) get_post_meta( $plan_id, '_sv_plan_course_ids', true ) );
			if ( $all_access || in_array( (int) $course_id, $courses, true ) ) {
				SV_P2_Subscriptions::grant_subscription( $user_id, $plan_id, 0 );
				return;
			}
		}
	}

	// ---------------------------------------------------------------------
	// Addons / settings helpers
	// ---------------------------------------------------------------------

	public static function addon_defaults() {
		return array(
			'email' => 1, 'gradebook' => 1, 'certificate' => 1, 'content_drip' => 1,
			'course_bundle' => 1, 'assignments' => 1, 'quiz' => 1, 'google_classroom' => 1,
			'zoom' => 1, 'google_meet' => 1, 'calendar' => 1, 'rest_api' => 1,
			'multi_instructors' => 1, 'course_preview' => 1, 'social_login' => 1,
			'ai_studio' => 1, 'qa' => 1, 'community' => 1, 'newsletter' => 1,
			'seo' => 1, 'analytics' => 1, 'backup' => 1, 'guard' => 1,
		);
	}

	public static function addon_enabled( $key ) {
		$state = get_option( 'sv_replica_addons', array() );
		$state = is_array( $state ) ? $state : array();
		if ( isset( $state[ $key ] ) ) {
			return ! empty( $state[ $key ] );
		}
		$defaults = self::addon_defaults();
		return ! empty( $defaults[ $key ] );
	}

	public static function set_addon( $key, $enabled ) {
		$state = get_option( 'sv_replica_addons', array() );
		$state = is_array( $state ) ? $state : array();
		$old   = self::addon_enabled( $key ) ? 1 : 0;
		$state[ $key ] = $enabled ? 1 : 0;
		update_option( 'sv_replica_addons', $state );
		self::log_change( 'addon:' . $key, $old, $enabled ? 1 : 0 );
	}

	public static function settings_get( $key, $default = null ) {
		if ( class_exists( 'SV_Settings' ) && method_exists( 'SV_Settings', 'get' ) ) {
			return SV_Settings::get( $key, $default );
		}
		$all = get_option( 'sv_lms_settings', array() );
		return is_array( $all ) && array_key_exists( $key, $all ) ? $all[ $key ] : $default;
	}

	/** Course IDs visible to user: null = all (admin), array for instructors. */
	public static function visible_course_ids( $user_id = 0 ) {
		$user_id = $user_id ? (int) $user_id : get_current_user_id();
		if ( user_can( $user_id, 'manage_options' ) || user_can( $user_id, 'sv_manage_all_courses' ) ) {
			return null;
		}
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT p.ID FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_sv_instructor_id'
			 WHERE p.post_type = 'sv_course' AND (p.post_author = %d OR m.meta_value = %d)",
			$user_id, $user_id
		) );
		// Multi-instructor meta.
		$multi = $wpdb->get_col( $wpdb->prepare(
			"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_sv_instructors' AND meta_value LIKE %s",
			'%"' . $user_id . '"%'
		) );
		return array_values( array_unique( array_map( 'absint', array_merge( $ids, $multi ) ) ) );
	}

	public static function can_manage_course( $course_id, $user_id = 0 ) {
		$user_id = $user_id ? (int) $user_id : get_current_user_id();
		if ( user_can( $user_id, 'manage_options' ) || user_can( $user_id, 'sv_manage_all_courses' ) ) {
			return true;
		}
		if ( ! user_can( $user_id, 'sv_manage_courses' ) ) {
			return false;
		}
		$visible = self::visible_course_ids( $user_id );
		return $visible === null || in_array( (int) $course_id, $visible, true );
	}

	// ---------------------------------------------------------------------
	// AJAX helpers
	// ---------------------------------------------------------------------

	/** Verify nonce + capability for AJAX. Sends JSON error and dies on failure. */
	public static function check_ajax( $cap = 'sv_manage_courses' ) {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( $cap ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do that.', 'skillzversity-lms' ) ), 403 );
		}
		return get_current_user_id();
	}

	public static function json_ok( $data = array(), $message = '' ) {
		if ( $message !== '' ) {
			$data['message'] = $message;
		}
		wp_send_json_success( $data );
	}

	public static function json_err( $message, $status = 400 ) {
		wp_send_json_error( array( 'message' => $message ), $status );
	}

	// ---------------------------------------------------------------------
	// UI helpers
	// ---------------------------------------------------------------------

	public static function page_open( $title, $actions_html = '' ) {
		echo '<div class="wrap sv-rp">';
		echo '<div class="sv-rp__head"><h1 class="sv-rp__title">' . esc_html( $title ) . '</h1>';
		if ( $actions_html ) {
			echo '<div class="sv-rp__head-actions">' . $actions_html . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built by callers with escaping.
		}
		echo '</div>';
	}

	public static function page_close() {
		self::confirm_modal();
		echo '<div class="sv-rp__toasts" aria-live="polite"></div>';
		echo '</div>';
	}

	public static function confirm_modal() {
		static $done = false;
		if ( $done ) {
			return;
		}
		$done = true;
		?>
		<div class="sv-rp__modal-backdrop" id="svr-confirm-backdrop" hidden>
			<div class="sv-rp__modal sv-rp__modal--sm" role="dialog" aria-modal="true" aria-labelledby="svr-confirm-title">
				<h3 id="svr-confirm-title"><?php esc_html_e( 'Are you sure?', 'skillzversity-lms' ); ?></h3>
				<p id="svr-confirm-body"></p>
				<div class="sv-rp__modal-actions">
					<button type="button" class="sv-rp__btn sv-rp__btn--outline" id="svr-confirm-cancel"><?php esc_html_e( 'Cancel', 'skillzversity-lms' ); ?></button>
					<button type="button" class="sv-rp__btn sv-rp__btn--primary" id="svr-confirm-ok"><?php esc_html_e( 'Confirm', 'skillzversity-lms' ); ?></button>
				</div>
			</div>
		</div>
		<?php
	}

	/** Tutor-style list toolbar. $bulk: value=>label. $filters_html: popover inner HTML (form fields). */
	public static function toolbar( $args ) {
		$bulk         = $args['bulk'] ?? array();
		$search       = $args['search'] ?? '';
		$placeholder  = $args['search_placeholder'] ?? __( 'Search…', 'skillzversity-lms' );
		$filters_html = $args['filters_html'] ?? '';
		$extra        = $args['extra'] ?? '';
		$sort_html    = $args['sort_html'] ?? '';
		$has_filters  = ! empty( $args['has_filters'] );
		?>
		<div class="sv-rp__toolbar">
			<div class="sv-rp__toolbar-left">
				<?php if ( $bulk ) : ?>
					<select class="sv-rp__select sv-rp__bulk-select" id="svr-bulk-action" aria-label="<?php esc_attr_e( 'Bulk action', 'skillzversity-lms' ); ?>">
						<option value=""><?php esc_html_e( 'Bulk Action', 'skillzversity-lms' ); ?></option>
						<?php foreach ( $bulk as $value => $label ) : ?>
							<option value="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<button type="button" class="sv-rp__btn sv-rp__btn--outline" id="svr-bulk-apply"><?php esc_html_e( 'Apply', 'skillzversity-lms' ); ?></button>
				<?php endif; ?>
				<?php echo $extra; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			</div>
			<div class="sv-rp__toolbar-right">
				<?php if ( $filters_html ) : ?>
					<div class="sv-rp__filter-wrap">
						<button type="button" class="sv-rp__btn sv-rp__btn--outline<?php echo $has_filters ? ' is-active' : ''; ?>" data-svr-filter-toggle aria-expanded="false">
							<span class="dashicons dashicons-filter"></span> <?php esc_html_e( 'Filters', 'skillzversity-lms' ); ?>
						</button>
						<div class="sv-rp__filter-popover" data-svr-filter-popover hidden>
							<button type="button" class="sv-rp__filter-close" data-svr-filter-close aria-label="<?php esc_attr_e( 'Close', 'skillzversity-lms' ); ?>">&times;</button>
							<?php echo $filters_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
							<button type="submit" class="sv-rp__btn sv-rp__btn--primary sv-rp__filter-apply"><?php esc_html_e( 'Apply Filters', 'skillzversity-lms' ); ?></button>
						</div>
					</div>
				<?php endif; ?>
				<?php echo $sort_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<label class="sv-rp__search">
					<span class="dashicons dashicons-search"></span>
					<input type="search" name="search" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php echo esc_attr( $placeholder ); ?>">
				</label>
				<button type="submit" class="sv-rp__btn sv-rp__btn--outline"><?php esc_html_e( 'Search', 'skillzversity-lms' ); ?></button>
			</div>
		</div>
		<?php
	}

	/** Counted status <select> for filter popovers. $options: value => [label, count|null]. */
	public static function counted_select( $name, $current, $options, $label = '' ) {
		echo '<label class="sv-rp__filter-field">';
		if ( $label ) {
			echo '<span>' . esc_html( $label ) . '</span>';
		}
		echo '<select name="' . esc_attr( $name ) . '" class="sv-rp__select">';
		foreach ( $options as $value => $opt ) {
			$text = is_array( $opt ) ? $opt[0] . ( isset( $opt[1] ) && $opt[1] !== null ? ' (' . number_format_i18n( $opt[1] ) . ')' : '' ) : $opt;
			echo '<option value="' . esc_attr( $value ) . '"' . selected( (string) $current, (string) $value, false ) . '>' . esc_html( $text ) . '</option>';
		}
		echo '</select></label>';
	}

	public static function date_field( $name, $current, $label = '' ) {
		echo '<label class="sv-rp__filter-field">';
		if ( $label ) {
			echo '<span>' . esc_html( $label ) . '</span>';
		}
		echo '<input type="date" name="' . esc_attr( $name ) . '" value="' . esc_attr( $current ) . '" class="sv-rp__input">';
		echo '</label>';
	}

	/** Table head with sortable columns. $cols: key => [label, sortable_bool, class]. */
	public static function table_open( $cols, $orderby = '', $order = 'desc', $checkbox = true ) {
		echo '<div class="sv-rp__table-wrap"><table class="sv-rp__table"><thead><tr>';
		if ( $checkbox ) {
			echo '<th class="sv-rp__col-check"><input type="checkbox" data-svr-select-all aria-label="' . esc_attr__( 'Select all', 'skillzversity-lms' ) . '"></th>';
		}
		foreach ( $cols as $key => $col ) {
			$label    = is_array( $col ) ? $col[0] : $col;
			$sortable = is_array( $col ) && ! empty( $col[1] );
			$class    = is_array( $col ) && ! empty( $col[2] ) ? ' ' . $col[2] : '';
			if ( $sortable ) {
				$next = ( $orderby === $key && $order === 'asc' ) ? 'desc' : 'asc';
				$url  = add_query_arg( array( 'orderby' => $key, 'order' => $next ) );
				$arrow = $orderby === $key ? ( $order === 'asc' ? '▲' : '▼' ) : '↕';
				echo '<th class="sv-rp__sortable' . esc_attr( $class ) . '"><a href="' . esc_url( $url ) . '">' . esc_html( $label ) . ' <span class="sv-rp__sort-arrow">' . esc_html( $arrow ) . '</span></a></th>';
			} else {
				echo '<th class="' . esc_attr( trim( $class ) ) . '">' . esc_html( $label ) . '</th>';
			}
		}
		echo '</tr></thead><tbody>';
	}

	public static function table_close() {
		echo '</tbody></table></div>';
	}

	public static function pagination( $total, $per_page, $page ) {
		$pages = max( 1, (int) ceil( $total / max( 1, $per_page ) ) );
		if ( $pages <= 1 ) {
			echo '<div class="sv-rp__pagination"><span class="sv-rp__page-info">' . esc_html( sprintf( __( '%s items', 'skillzversity-lms' ), number_format_i18n( $total ) ) ) . '</span></div>';
			return;
		}
		$link = function ( $p, $label, $disabled = false ) {
			if ( $disabled ) {
				return '<span class="sv-rp__page-btn is-disabled">' . esc_html( $label ) . '</span>';
			}
			return '<a class="sv-rp__page-btn" href="' . esc_url( add_query_arg( 'paged', $p ) ) . '">' . esc_html( $label ) . '</a>';
		};
		echo '<div class="sv-rp__pagination">';
		echo $link( 1, '«', $page <= 1 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo $link( $page - 1, '‹', $page <= 1 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<span class="sv-rp__page-info">' . esc_html( sprintf( __( 'Page %1$s of %2$s', 'skillzversity-lms' ), number_format_i18n( $page ), number_format_i18n( $pages ) ) ) . '</span>';
		echo $link( $page + 1, '›', $page >= $pages ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo $link( $pages, '»', $page >= $pages ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '</div>';
	}

	/** Pill badge. $tone: green|amber|grey|red|purple|blue. */
	public static function badge( $text, $tone = 'grey' ) {
		return '<span class="sv-rp__badge sv-rp__badge--' . esc_attr( $tone ) . '">' . esc_html( $text ) . '</span>';
	}

	public static function status_badge( $status ) {
		$map = array(
			'publish' => array( __( 'Publish', 'skillzversity-lms' ), 'green' ),
			'published' => array( __( 'Published', 'skillzversity-lms' ), 'green' ),
			'paid' => array( __( 'Paid', 'skillzversity-lms' ), 'green' ),
			'completed' => array( __( 'Completed', 'skillzversity-lms' ), 'green' ),
			'complete' => array( __( 'Completed', 'skillzversity-lms' ), 'green' ),
			'approved' => array( __( 'Approved', 'skillzversity-lms' ), 'green' ),
			'active' => array( __( 'Active', 'skillzversity-lms' ), 'green' ),
			'pass' => array( __( 'Pass', 'skillzversity-lms' ), 'green' ),
			'passed' => array( __( 'Pass', 'skillzversity-lms' ), 'green' ),
			'graded' => array( __( 'Graded', 'skillzversity-lms' ), 'green' ),
			'pending' => array( __( 'Pending', 'skillzversity-lms' ), 'amber' ),
			'pending_review' => array( __( 'Pending', 'skillzversity-lms' ), 'amber' ),
			'submitted' => array( __( 'Pending', 'skillzversity-lms' ), 'amber' ),
			'on-hold' => array( __( 'On Hold', 'skillzversity-lms' ), 'amber' ),
			'processing' => array( __( 'Processing', 'skillzversity-lms' ), 'blue' ),
			'draft' => array( __( 'Draft', 'skillzversity-lms' ), 'grey' ),
			'incomplete' => array( __( 'Incomplete', 'skillzversity-lms' ), 'grey' ),
			'private' => array( __( 'Private', 'skillzversity-lms' ), 'grey' ),
			'future' => array( __( 'Scheduled', 'skillzversity-lms' ), 'blue' ),
			'unpaid' => array( __( 'Unpaid', 'skillzversity-lms' ), 'red' ),
			'expired' => array( __( 'Expired', 'skillzversity-lms' ), 'red' ),
			'cancelled' => array( __( 'Cancelled', 'skillzversity-lms' ), 'red' ),
			'canceled' => array( __( 'Cancelled', 'skillzversity-lms' ), 'red' ),
			'fail' => array( __( 'Fail', 'skillzversity-lms' ), 'red' ),
			'failed' => array( __( 'Fail', 'skillzversity-lms' ), 'red' ),
			'refunded' => array( __( 'Refunded', 'skillzversity-lms' ), 'purple' ),
			'trash' => array( __( 'Trash', 'skillzversity-lms' ), 'grey' ),
			'blocked' => array( __( 'Blocked', 'skillzversity-lms' ), 'red' ),
			'rejected' => array( __( 'Rejected', 'skillzversity-lms' ), 'red' ),
			'inactive' => array( __( 'Inactive', 'skillzversity-lms' ), 'grey' ),
		);
		$key = strtolower( (string) $status );
		if ( isset( $map[ $key ] ) ) {
			return self::badge( $map[ $key ][0], $map[ $key ][1] );
		}
		return self::badge( ucwords( str_replace( array( '_', '-' ), ' ', $key ) ), 'grey' );
	}

	/** Inline status dropdown (AJAX). $action: ajax action name; $id: entity id. */
	public static function status_dropdown( $action, $id, $current, $options, $extra = array() ) {
		$attrs = '';
		foreach ( $extra as $k => $v ) {
			$attrs .= ' data-' . esc_attr( $k ) . '="' . esc_attr( $v ) . '"';
		}
		echo '<select class="sv-rp__status-select" data-svr-status-dropdown data-action="' . esc_attr( $action ) . '" data-id="' . esc_attr( $id ) . '"' . $attrs . ' aria-label="' . esc_attr__( 'Change status', 'skillzversity-lms' ) . '">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		foreach ( $options as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( (string) $current, (string) $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
	}

	/** Kebab menu. $items: list of [label, url|null, attrs_array, danger_bool]. */
	public static function kebab( $items ) {
		echo '<span class="sv-rp__kebab-wrap"><button type="button" class="sv-rp__kebab" data-svr-kebab aria-haspopup="true" aria-expanded="false" aria-label="' . esc_attr__( 'More actions', 'skillzversity-lms' ) . '">⋮</button>';
		echo '<span class="sv-rp__kebab-menu" hidden>';
		foreach ( $items as $item ) {
			$label  = $item[0];
			$url    = $item[1] ?? null;
			$attrs  = $item[2] ?? array();
			$danger = ! empty( $item[3] );
			$attr_s = '';
			foreach ( $attrs as $k => $v ) {
				$attr_s .= ' ' . esc_attr( $k ) . '="' . esc_attr( $v ) . '"';
			}
			$class = 'sv-rp__kebab-item' . ( $danger ? ' is-danger' : '' );
			if ( $url ) {
				echo '<a class="' . esc_attr( $class ) . '" href="' . esc_url( $url ) . '"' . $attr_s . '>' . esc_html( $label ) . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			} else {
				echo '<button type="button" class="' . esc_attr( $class ) . '"' . $attr_s . '>' . esc_html( $label ) . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
		}
		echo '</span></span>';
	}

	public static function empty_state( $message = '', $cta_html = '' ) {
		$message = $message ? $message : __( 'No Data Found.', 'skillzversity-lms' );
		echo '<div class="sv-rp__empty">';
		echo '<svg class="sv-rp__empty-art" viewBox="0 0 120 90" aria-hidden="true"><rect x="10" y="18" width="100" height="62" rx="8" fill="#eef2ff"/><rect x="24" y="34" width="72" height="8" rx="4" fill="#c7d2fe"/><rect x="24" y="50" width="48" height="8" rx="4" fill="#dbe4ff"/><circle cx="92" cy="24" r="10" fill="#ffe3c2"/></svg>';
		echo '<p>' . esc_html( $message ) . '</p>';
		if ( $cta_html ) {
			echo $cta_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '</div>';
	}

	public static function avatar( $user, $size = 32 ) {
		$user = is_object( $user ) ? $user : get_userdata( (int) $user );
		if ( ! $user ) {
			return '<span class="sv-rp__avatar sv-rp__avatar--initials" style="width:' . (int) $size . 'px;height:' . (int) $size . 'px">?</span>';
		}
		$img = get_avatar( $user->ID, $size );
		if ( $img ) {
			return '<span class="sv-rp__avatar" style="width:' . (int) $size . 'px;height:' . (int) $size . 'px">' . $img . '</span>';
		}
		$initials = '';
		foreach ( preg_split( '/\s+/', trim( $user->display_name ) ) as $part ) {
			$initials .= mb_strtoupper( mb_substr( $part, 0, 1 ) );
			if ( mb_strlen( $initials ) >= 2 ) {
				break;
			}
		}
		$hue = ( $user->ID * 47 ) % 360;
		return '<span class="sv-rp__avatar sv-rp__avatar--initials" style="width:' . (int) $size . 'px;height:' . (int) $size . 'px;background:hsl(' . $hue . ',65%,45%)">' . esc_html( $initials ) . '</span>';
	}

	public static function date_fmt( $datetime ) {
		if ( ! $datetime ) {
			return '—';
		}
		$ts = is_numeric( $datetime ) ? (int) $datetime : strtotime( $datetime );
		if ( ! $ts ) {
			return '—';
		}
		return wp_date( 'F j, Y g:i a', $ts );
	}

	public static function money( $amount ) {
		if ( function_exists( 'wc_price' ) ) {
			// wc_price() encodes the currency symbol as an entity (&#36;);
			// strip_tags alone leaves the raw entity in plain-text output.
			return html_entity_decode( wp_strip_all_tags( wc_price( (float) $amount ) ), ENT_QUOTES, 'UTF-8' );
		}
		return '$' . number_format_i18n( (float) $amount, 2 );
	}

	/** Settings-style field row (label+desc left, control right). */
	public static function field_row( $label, $desc, $control_html, $wide = false ) {
		echo '<div class="sv-rp__row' . ( $wide ? ' is-wide' : '' ) . '">';
		echo '<div class="sv-rp__row-label"><span class="sv-rp__row-label-text">' . esc_html( $label ) . '</span>';
		if ( $desc ) {
			echo '<span class="sv-rp__row-desc">' . esc_html( $desc ) . '</span>';
		}
		echo '</div><div class="sv-rp__row-control">' . $control_html . '</div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	public static function toggle( $name, $checked, $attrs = array() ) {
		$attr_s = '';
		foreach ( $attrs as $k => $v ) {
			$attr_s .= ' ' . esc_attr( $k ) . '="' . esc_attr( $v ) . '"';
		}
		return '<label class="sv-rp__toggle"><input type="checkbox" name="' . esc_attr( $name ) . '" value="1"' . checked( $checked, true, false ) . $attr_s . '><span class="sv-rp__toggle-ui"></span></label>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	public static function card_open( $title = '' ) {
		if ( $title ) {
			echo '<h3 class="sv-rp__section-title">' . esc_html( $title ) . '</h3>';
		}
		echo '<div class="sv-rp__card">';
	}

	public static function card_close() {
		echo '</div>';
	}

	/** Inline SVG line/area chart. $series: list of [label, value]. */
	public static function line_chart( $series, $height = 180 ) {
		if ( ! $series ) {
			return '<div class="sv-rp__chart-empty">' . esc_html__( 'No data for this period.', 'skillzversity-lms' ) . '</div>';
		}
		$w = 720;
		$h = $height;
		$pad = 28;
		$max = max( array_map( function ( $p ) { return (float) $p[1]; }, $series ) );
		$max = $max > 0 ? $max : 1;
		$n = count( $series );
		$points = array();
		foreach ( $series as $i => $p ) {
			$x = $n > 1 ? $pad + ( $i / ( $n - 1 ) ) * ( $w - 2 * $pad ) : $w / 2;
			$y = $h - $pad - ( (float) $p[1] / $max ) * ( $h - 2 * $pad );
			$points[] = round( $x, 1 ) . ',' . round( $y, 1 );
		}
		$line = implode( ' ', $points );
		$area = $pad . ',' . ( $h - $pad ) . ' ' . $line . ' ' . ( $w - $pad ) . ',' . ( $h - $pad );
		$svg  = '<svg class="sv-rp__chart" viewBox="0 0 ' . $w . ' ' . $h . '" preserveAspectRatio="none" role="img">';
		$svg .= '<polygon points="' . esc_attr( $area ) . '" fill="rgba(11,61,255,.10)"/>';
		$svg .= '<polyline points="' . esc_attr( $line ) . '" fill="none" stroke="#0B3DFF" stroke-width="2.5" stroke-linejoin="round" stroke-linecap="round"/>';
		foreach ( $series as $i => $p ) {
			list( $x, $y ) = explode( ',', $points[ $i ] );
			$svg .= '<circle cx="' . esc_attr( $x ) . '" cy="' . esc_attr( $y ) . '" r="3.5" fill="#0B3DFF"><title>' . esc_html( $p[0] . ': ' . $p[1] ) . '</title></circle>';
		}
		$svg .= '</svg>';
		// X labels: first, middle, last.
		$svg .= '<div class="sv-rp__chart-labels"><span>' . esc_html( $series[0][0] ) . '</span>';
		if ( $n > 2 ) {
			$svg .= '<span>' . esc_html( $series[ (int) floor( $n / 2 ) ][0] ) . '</span>';
		}
		$svg .= '<span>' . esc_html( $series[ $n - 1 ][0] ) . '</span></div>';
		return $svg;
	}
}
