<?php
/**
 * Skillzversity LMS — settings enforcement layer.
 *
 * Turns SV_Settings values into real behaviour for the areas not owned by
 * the domain classes themselves:
 *  - Auth: registration gates, login/register pages, post-login redirect,
 *    password policy + expiry, instructor auto-approval.
 *  - Marketplace: application gates, publish controls + admin review.
 *  - Catalogue: course visibility (archive/search listings), archive size.
 *  - Player assets (sv-player-settings) + spotlight body class + lesson
 *    comments availability.
 *  - Become-instructor CTA filters shared by theme + shortcodes.
 *
 * Domain enforcement lives with its owner: SV_Progress (strict/video/
 * retake), SV_Quiz (attempts/timer/final grade), SV_Enrollment (expiry/
 * content access), SV_Shortcodes (player), SV_Admin (builder matrix),
 * SV_WooCommerce (gifting/paywall), SV_AI (AI settings), SV_2FA,
 * SV_Notifications_Center.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_Settings_Enforcement {

	public static function register() {
		// Player assets.
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_player_assets' ), 5 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'maybe_enqueue_player_assets' ), 20 );
		add_filter( 'body_class', array( __CLASS__, 'body_classes' ) );

		// Catalogue visibility + archive size.
		add_action( 'pre_get_posts', array( __CLASS__, 'catalogue_queries' ) );

		// Lesson comments availability.
		add_filter( 'comments_open', array( __CLASS__, 'lesson_comments_open' ), 10, 2 );

		// Marketplace / instructor workflow.
		add_action( 'admin_post_sv_p2_apply_instructor', array( __CLASS__, 'block_instructor_application' ), 1 );
		add_filter( 'do_shortcode_tag', array( __CLASS__, 'gate_apply_shortcode' ), 10, 2 );
		add_filter( 'wp_insert_post_data', array( __CLASS__, 'publish_controls' ), 20, 2 );
		add_action( 'save_post_sv_course', array( __CLASS__, 'maybe_fire_review_action' ), 99, 2 );
		add_action( 'admin_post_sv_instructor_publish_course', array( __CLASS__, 'handle_instructor_publish' ) );
		add_action( 'admin_post_sv_course_approve', array( __CLASS__, 'handle_course_approve' ) );
		add_action( 'admin_post_sv_course_reject', array( __CLASS__, 'handle_course_reject' ) );
		add_filter( 'post_row_actions', array( __CLASS__, 'course_row_actions' ), 10, 2 );
		add_action( 'admin_notices', array( __CLASS__, 'admin_notices' ) );
		add_filter( 'sv_become_instructor_url', array( __CLASS__, 'become_instructor_url' ) );
		add_filter( 'sv_become_instructor_text', array( __CLASS__, 'become_instructor_text' ) );

		// Auth.
		add_filter( 'login_url', array( __CLASS__, 'login_url' ), 10, 3 );
		add_filter( 'register_url', array( __CLASS__, 'register_url' ) );
		add_filter( 'login_redirect', array( __CLASS__, 'login_redirect' ), 10, 3 );
		add_filter( 'login_message', array( __CLASS__, 'login_message' ) );
		add_filter( 'registration_errors', array( __CLASS__, 'registration_gate' ), 10, 3 );
		add_filter( 'the_content', array( __CLASS__, 'registration_page_gate' ) );
		add_action( 'sv_p2_instructor_application_submitted', array( __CLASS__, 'maybe_auto_approve_instructor' ), 20, 2 );

		// Password policy + expiry.
		add_filter( 'registration_errors', array( __CLASS__, 'password_policy_registration' ), 20, 3 );
		add_filter( 'validate_password_reset', array( __CLASS__, 'password_policy_reset' ), 10, 2 );
		add_action( 'user_profile_update_errors', array( __CLASS__, 'password_policy_profile' ), 10, 3 );
		add_action( 'after_password_reset', array( __CLASS__, 'stamp_password_changed' ), 10, 2 );
		add_action( 'profile_update', array( __CLASS__, 'stamp_password_changed_profile' ), 10, 2 );
		add_action( 'user_register', array( __CLASS__, 'stamp_password_changed_register' ) );
		add_action( 'wp_login', array( __CLASS__, 'check_password_expiry_on_login' ), 10, 2 );
	}

	// ---------------------------------------------------------------------
	// Helpers
	// ---------------------------------------------------------------------

	public static function s( $key, $default = null ) {
		return class_exists( 'SV_Settings' ) ? SV_Settings::get( $key, $default ) : $default;
	}

	public static function sb( $key, $default = false ) {
		return class_exists( 'SV_Settings' ) ? SV_Settings::bool( $key, $default ) : (bool) $default;
	}

	/** Instructor applications are open only when the marketplace + instructor registration are on. */
	public static function applications_open() {
		return self::sb( 'marketplace_enabled', true ) && self::sb( 'instructor_registration', true );
	}

	public static function is_instructor_user( $user ) {
		$user = is_object( $user ) ? $user : get_userdata( (int) $user );
		if ( ! $user ) {
			return false;
		}
		return in_array( 'sv_instructor', (array) $user->roles, true ) || user_can( $user, 'sv_manage_courses' );
	}

	/** Course IDs a viewer may see in listings when Course Visibility is off. */
	public static function visible_course_ids( $user_id ) {
		if ( ! $user_id ) {
			return array( 0 );
		}
		if ( user_can( $user_id, 'manage_options' ) ) {
			return array(); // Empty = unrestricted (callers check admin first).
		}
		$ids = array();
		foreach ( SV_Enrollment::my_courses( $user_id ) as $row ) {
			$ids[] = (int) $row->course_id;
		}
		if ( self::is_instructor_user( $user_id ) ) {
			$own = get_posts( array(
				'post_type'      => 'sv_course',
				'post_status'    => array( 'publish', 'draft', 'pending' ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_query'     => array( array( 'key' => '_sv_instructor_id', 'value' => (int) $user_id ) ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			) );
			$authored = get_posts( array(
				'post_type'      => 'sv_course',
				'post_status'    => array( 'publish', 'draft', 'pending' ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'author'         => (int) $user_id,
			) );
			$ids = array_merge( $ids, array_map( 'intval', (array) $own ), array_map( 'intval', (array) $authored ) );
		}
		$ids = array_values( array_unique( array_filter( $ids ) ) );
		return $ids ? $ids : array( 0 );
	}

	// ---------------------------------------------------------------------
	// Player assets + body classes
	// ---------------------------------------------------------------------

	public static function register_player_assets() {
		wp_register_style( 'sv-player-settings', SV_LMS_URL . 'assets/css/sv-player-settings.css', array(), SV_LMS_VERSION . '.' . filemtime( SV_LMS_DIR . 'assets/css/sv-player-settings.css' ) );
		wp_register_script( 'sv-player-settings', SV_LMS_URL . 'assets/js/sv-player-settings.js', array(), SV_LMS_VERSION, true );
		wp_localize_script( 'sv-player-settings', 'svPlayerSettings', array(
			'ajaxUrl'        => admin_url( 'admin-ajax.php' ),
			'nonce'          => wp_create_nonce( 'sv_lms_nonce' ),
			'autoLoadNext'   => self::sb( 'auto_load_next', false ),
			'videoControl'   => self::sb( 'video_completion_control', false ),
			'protectContent' => self::sb( 'content_protection', false ) && self::sb( 'disable_right_click', false ),
			'i18n'           => array(
				'completeCourse' => __( 'Complete course', 'skillzversity-lms' ),
				'courseComplete' => __( '🎉 Course complete!', 'skillzversity-lms' ),
				'viewCertificate' => __( 'View your certificate', 'skillzversity-lms' ),
				'retakeConfirm'  => __( 'Retake this course? Your progress and certificate will be reset so you can earn them again.', 'skillzversity-lms' ),
				'videoHint'      => __( 'Watch at least %1$d%% of this video to mark it complete (you are at %2$d%%).', 'skillzversity-lms' ),
				'markedComplete' => __( '✓ Marked complete.', 'skillzversity-lms' ),
				'timeExpiredSubmit' => __( 'Time expired — submitting your answers…', 'skillzversity-lms' ),
				'questionOf'     => __( 'Question %1$d of %2$d', 'skillzversity-lms' ),
			),
		) );
	}

	public static function maybe_enqueue_player_assets() {
		if ( is_admin() ) {
			return;
		}
		$needed = false;
		if ( get_query_var( 'sv_learn' ) || get_query_var( 'sv_quiz_page' ) ) {
			$needed = true;
		} elseif ( is_singular( 'sv_course' ) ) {
			$needed = true;
		} else {
			$post = get_post();
			if ( $post && is_string( $post->post_content ) ) {
				foreach ( array( 'sv_learn', 'sv_dashboard', 'sv_instructor', 'sv_course', 'sv_enroll_button', 'sv_courses', 'sv_notifications' ) as $tag ) {
					if ( has_shortcode( $post->post_content, $tag ) ) {
						$needed = true;
						break;
					}
				}
			}
		}
		if ( $needed ) {
			wp_enqueue_style( 'sv-player-settings' );
			wp_enqueue_script( 'sv-player-settings' );
		}
	}

	public static function body_classes( $classes ) {
		if ( ( get_query_var( 'sv_learn' ) || get_query_var( 'sv_quiz_page' ) ) && self::sb( 'spotlight_mode', false ) ) {
			$classes[] = 'sv-spotlight-mode';
		}
		return $classes;
	}

	// ---------------------------------------------------------------------
	// Catalogue
	// ---------------------------------------------------------------------

	/**
	 * Course Visibility off: hide courses from archive/search listings for
	 * everyone except admins and viewers enrolled in (or teaching) them.
	 * Direct course URLs keep working and show the enrol page — listings
	 * are hidden, courses are not made private. Archive size comes from
	 * courses_per_page.
	 */
	public static function catalogue_queries( $query ) {
		if ( is_admin() || ! $query->is_main_query() ) {
			return;
		}
		$is_course_archive = $query->is_post_type_archive( 'sv_course' ) || $query->is_tax( 'sv_course_category' );
		if ( $is_course_archive ) {
			$query->set( 'posts_per_page', max( 1, (int) self::s( 'courses_per_page', 12 ) ) );
		}
		if ( self::sb( 'course_visibility', true ) ) {
			return;
		}
		$post_types = (array) $query->get( 'post_type' );
		$is_course_search = $query->is_search() && ( empty( $post_types ) || in_array( 'sv_course', $post_types, true ) || in_array( 'any', $post_types, true ) );
		if ( ! $is_course_archive && ! $is_course_search ) {
			return;
		}
		if ( current_user_can( 'manage_options' ) ) {
			return;
		}
		$visible = self::visible_course_ids( get_current_user_id() );
		if ( $is_course_search && ! $is_course_archive ) {
			// Mixed search: keep non-course results, restrict course results
			// by excluding hidden courses from the course slice. post__in
			// would drop other post types, so exclude hidden course IDs.
			$all = get_posts( array( 'post_type' => 'sv_course', 'post_status' => 'publish', 'posts_per_page' => -1, 'fields' => 'ids' ) );
			$hidden = array_values( array_diff( array_map( 'intval', (array) $all ), $visible ) );
			if ( $hidden ) {
				$existing = (array) $query->get( 'post__not_in' );
				$query->set( 'post__not_in', array_merge( $existing, $hidden ) );
			}
			return;
		}
		$query->set( 'post__in', $visible );
	}

	public static function lesson_comments_open( $open, $post_id ) {
		if ( $post_id && 'sv_lesson' === get_post_type( $post_id ) && self::sb( 'lesson_comments', false ) ) {
			return true;
		}
		return $open;
	}

	// ---------------------------------------------------------------------
	// Marketplace / instructor workflow
	// ---------------------------------------------------------------------

	public static function block_instructor_application() {
		if ( ! self::applications_open() ) {
			wp_die( esc_html__( 'Instructor applications are currently closed.', 'skillzversity-lms' ) );
		}
	}

	public static function gate_apply_shortcode( $output, $tag ) {
		if ( 'sv_instructor_apply' === $tag && ! self::applications_open() ) {
			return '<div class="sv-card"><p>' . esc_html__( 'Instructor applications are currently closed.', 'skillzversity-lms' ) . '</p></div>';
		}
		return $output;
	}

	public static function become_instructor_text( $text ) {
		$setting = (string) self::s( 'become_instructor_text', '' );
		return '' !== $setting ? $setting : $text;
	}

	public static function become_instructor_url( $url ) {
		if ( 'page' === (string) self::s( 'instructor_registration_form', 'builtin' ) ) {
			$page_id = (int) self::s( 'instructor_registration_page', 0 );
			$link = $page_id ? get_permalink( $page_id ) : '';
			return $link ? $link : $url;
		}
		// Built-in form: the page hosting [sv_instructor_apply], else /teach/.
		$cached = get_transient( 'sv_instructor_apply_page' );
		if ( false === $cached ) {
			$cached = 0;
			$pages = get_posts( array( 'post_type' => 'page', 'post_status' => 'publish', 'posts_per_page' => 50, 's' => 'sv_instructor_apply' ) );
			foreach ( (array) $pages as $page ) {
				if ( has_shortcode( (string) $page->post_content, 'sv_instructor_apply' ) ) {
					$cached = (int) $page->ID;
					break;
				}
			}
			set_transient( 'sv_instructor_apply_page', $cached, HOUR_IN_SECONDS );
		}
		if ( $cached ) {
			$link = get_permalink( (int) $cached );
			if ( $link ) {
				return $link;
			}
		}
		return $url;
	}

	private static $review_pending = array();

	/**
	 * Instructor publish controls: non-admin instructors publishing a
	 * course are forced to draft (publishing disabled) or pending review.
	 */
	public static function publish_controls( $data, $postarr ) {
		if ( empty( $data['post_type'] ) || 'sv_course' !== $data['post_type'] ) {
			return $data;
		}
		if ( empty( $data['post_status'] ) || 'publish' !== $data['post_status'] ) {
			return $data;
		}
		$user = wp_get_current_user();
		if ( ! $user || ! $user->ID || user_can( $user, 'manage_options' ) ) {
			return $data;
		}
		if ( ! user_can( $user, 'sv_manage_courses' ) ) {
			return $data;
		}
		if ( ! self::sb( 'instructor_publish_course', true ) ) {
			$data['post_status'] = 'draft';
			set_transient( 'sv_publish_blocked_' . $user->ID, 1, 300 );
			return $data;
		}
		if ( self::sb( 'instructor_publish_review', false ) || self::sb( 'publish_review_admin', false ) ) {
			$data['post_status'] = 'pending';
			if ( ! empty( $postarr['ID'] ) ) {
				self::$review_pending[ (int) $postarr['ID'] ] = (int) $user->ID;
			}
			set_transient( 'sv_publish_review_' . $user->ID, 1, 300 );
		}
		return $data;
	}

	public static function maybe_fire_review_action( $post_id, $post ) {
		if ( isset( self::$review_pending[ (int) $post_id ] ) && 'pending' === $post->post_status ) {
			$user_id = self::$review_pending[ (int) $post_id ];
			unset( self::$review_pending[ (int) $post_id ] );
			do_action( 'sv_course_submitted_for_review', (int) $post_id, $user_id );
		}
	}

	public static function handle_instructor_publish() {
		$course_id = isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0;
		if ( ! $course_id || ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'sv_instructor_publish_' . $course_id ) ) {
			wp_die( esc_html__( 'Security check failed.', 'skillzversity-lms' ) );
		}
		if ( ! current_user_can( 'edit_post', $course_id ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		$course = get_post( $course_id );
		if ( ! $course || 'sv_course' !== $course->post_type ) {
			wp_die( esc_html__( 'Course not found.', 'skillzversity-lms' ) );
		}
		if ( ! self::sb( 'marketplace_enabled', true ) && ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'The instructor marketplace is currently closed.', 'skillzversity-lms' ) );
		}
		wp_update_post( array( 'ID' => $course_id, 'post_status' => 'publish' ) );
		$fresh = get_post( $course_id );
		$redirect = wp_get_referer() ?: home_url( '/' );
		if ( self::sb( 'redirect_my_courses', false ) && ! self::sb( 'instructor_redirect_dashboard', true ) ) {
			$dashboard_page = (int) self::s( 'dashboard_page', 0 );
			$redirect = ( $dashboard_page ? get_permalink( $dashboard_page ) : home_url( '/dashboard/' ) ) . '#my-courses';
		}
		$flag = 'sv_published';
		if ( $fresh && 'pending' === $fresh->post_status ) {
			$flag = 'sv_in_review';
		} elseif ( $fresh && 'draft' === $fresh->post_status ) {
			$flag = 'sv_publish_blocked';
		}
		wp_safe_redirect( add_query_arg( $flag, '1', $redirect ) );
		exit;
	}

	public static function course_row_actions( $actions, $post ) {
		if ( 'sv_course' === $post->post_type && 'pending' === $post->post_status && current_user_can( 'manage_options' ) ) {
			$actions['sv_approve'] = '<a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=sv_course_approve&course_id=' . $post->ID ), 'sv_course_review_' . $post->ID ) ) . '">' . esc_html__( 'Approve & publish', 'skillzversity-lms' ) . '</a>';
			$actions['sv_reject'] = '<a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=sv_course_reject&course_id=' . $post->ID ), 'sv_course_review_' . $post->ID ) ) . '" style="color:#b32d2e">' . esc_html__( 'Reject', 'skillzversity-lms' ) . '</a>';
		}
		return $actions;
	}

	private static function review_course( $decision ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		$course_id = isset( $_REQUEST['course_id'] ) ? absint( $_REQUEST['course_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce checked next.
		if ( ! $course_id || ! isset( $_REQUEST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_REQUEST['_wpnonce'] ) ), 'sv_course_review_' . $course_id ) ) {
			wp_die( esc_html__( 'Security check failed.', 'skillzversity-lms' ) );
		}
		$course = get_post( $course_id );
		if ( ! $course || 'sv_course' !== $course->post_type ) {
			wp_die( esc_html__( 'Course not found.', 'skillzversity-lms' ) );
		}
		$instructor_id = SV_CPT::instructor_id( $course_id );
		if ( 'approve' === $decision ) {
			wp_update_post( array( 'ID' => $course_id, 'post_status' => 'publish' ) );
			do_action( 'sv_course_approved', $course_id, $instructor_id );
			$flag = 'sv_course_approved';
		} else {
			wp_update_post( array( 'ID' => $course_id, 'post_status' => 'draft' ) );
			do_action( 'sv_course_rejected', $course_id, $instructor_id );
			$flag = 'sv_course_rejected';
		}
		wp_safe_redirect( add_query_arg( $flag, '1', admin_url( 'edit.php?post_type=sv_course&post_status=pending' ) ) );
		exit;
	}

	public static function handle_course_approve() {
		self::review_course( 'approve' );
	}

	public static function handle_course_reject() {
		self::review_course( 'reject' );
	}

	public static function admin_notices() {
		$user_id = get_current_user_id();
		if ( get_transient( 'sv_publish_blocked_' . $user_id ) ) {
			delete_transient( 'sv_publish_blocked_' . $user_id );
			echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html__( 'Instructor publishing is disabled in Settings, so the course was saved as a draft.', 'skillzversity-lms' ) . '</p></div>';
		}
		if ( get_transient( 'sv_publish_review_' . $user_id ) ) {
			delete_transient( 'sv_publish_review_' . $user_id );
			echo '<div class="notice notice-info is-dismissible"><p>' . esc_html__( 'The course was submitted for admin review and will be published once approved.', 'skillzversity-lms' ) . '</p></div>';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice flags.
		if ( isset( $_GET['sv_course_approved'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Course approved and published.', 'skillzversity-lms' ) . '</p></div>';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['sv_course_rejected'] ) ) {
			echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html__( 'Course rejected and returned to draft.', 'skillzversity-lms' ) . '</p></div>';
		}
	}

	// ---------------------------------------------------------------------
	// Auth
	// ---------------------------------------------------------------------

	public static function login_url( $login_url, $redirect, $force_reauth ) {
		$page_id = (int) self::s( 'login_page', 0 );
		if ( $page_id ) {
			$link = get_permalink( $page_id );
			if ( $link ) {
				if ( $redirect ) {
					$link = add_query_arg( 'redirect_to', $redirect, $link );
				}
				return $link;
			}
		}
		return $login_url;
	}

	public static function register_url( $register_url ) {
		if ( ! self::sb( 'student_registration', true ) ) {
			return add_query_arg( 'sv_notice', 'registration_closed', wp_login_url() );
		}
		$page_id = (int) self::s( 'registration_page', 0 );
		if ( $page_id ) {
			$link = get_permalink( $page_id );
			if ( $link ) {
				return $link;
			}
		}
		return $register_url;
	}

	public static function login_redirect( $redirect_to, $requested_redirect_to, $user ) {
		if ( ! $user || ! isset( $user->ID ) || is_wp_error( $user ) ) {
			return $redirect_to;
		}
		if ( user_can( $user, 'manage_options' ) ) {
			return $redirect_to ? $redirect_to : admin_url();
		}
		// Honour an explicit destination (e.g. back to a course), otherwise
		// the configured post-login landing.
		if ( $requested_redirect_to && false === strpos( (string) $requested_redirect_to, 'wp-admin' ) ) {
			return $requested_redirect_to;
		}
		$setting = trim( (string) self::s( 'redirect_after_login', '' ) );
		if ( '' !== $setting ) {
			return 0 === strpos( $setting, 'http' ) ? esc_url_raw( $setting ) : home_url( '/' . ltrim( $setting, '/' ) );
		}
		$dashboard_page = (int) self::s( 'dashboard_page', 0 );
		if ( $dashboard_page ) {
			$link = get_permalink( $dashboard_page );
			if ( $link ) {
				return $link;
			}
		}
		return $redirect_to;
	}

	public static function login_message( $message ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice flag.
		$notice = isset( $_REQUEST['sv_notice'] ) ? sanitize_key( wp_unslash( $_REQUEST['sv_notice'] ) ) : '';
		if ( 'registration_closed' === $notice ) {
			$message .= '<p class="message">' . esc_html__( 'Student registration is currently closed. If you already have an account, log in below.', 'skillzversity-lms' ) . '</p>';
		} elseif ( 'password_expired' === $notice ) {
			$message .= '<p class="message">' . esc_html__( 'Your password has expired. Please reset it to continue.', 'skillzversity-lms' ) . '</p>';
		}
		return $message;
	}

	public static function registration_gate( $errors, $sanitized_user_login, $user_email ) {
		if ( ! self::sb( 'student_registration', true ) ) {
			$errors->add( 'sv_registration_closed', __( 'Student registration is currently closed.', 'skillzversity-lms' ) );
		}
		return $errors;
	}

	public static function registration_page_gate( $content ) {
		if ( self::sb( 'student_registration', true ) || ! is_page() ) {
			return $content;
		}
		$page_id = (int) self::s( 'registration_page', 0 );
		if ( $page_id && get_the_ID() === $page_id ) {
			return '<div class="sv-card"><p>' . esc_html__( 'Student registration is currently closed.', 'skillzversity-lms' ) . '</p><p><a class="sv-btn sv-btn--primary" href="' . esc_url( wp_login_url() ) . '">' . esc_html__( 'Log in', 'skillzversity-lms' ) . '</a></p></div>';
		}
		return $content;
	}

	/** Auto-approve instructor applications when the setting is on. */
	public static function maybe_auto_approve_instructor( $user_id, $app_id ) {
		if ( ! self::sb( 'auto_approve_instructors', false ) ) {
			return;
		}
		global $wpdb;
		$table = SV_DB::table( 'instructor_applications' );
		$app = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $app_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $app || 'pending' !== $app->status ) {
			return;
		}
		$wpdb->update( $table, array(
			'status'      => 'approved',
			'reviewed_at' => current_time( 'mysql' ),
			'reviewed_by' => 0,
		), array( 'id' => (int) $app_id ), array( '%s', '%s', '%d' ), array( '%d' ) );
		if ( ! get_role( 'sv_instructor' ) ) {
			SV_DB::add_roles_and_caps();
		}
		$user = get_userdata( $app->user_id );
		if ( $user ) {
			$user->add_role( 'sv_instructor' );
			update_user_meta( $app->user_id, 'sv_instructor_expertise', $app->expertise );
			update_user_meta( $app->user_id, 'sv_instructor_bio', $app->bio );
			if ( '' === (string) get_user_meta( $app->user_id, 'description', true ) ) {
				update_user_meta( $app->user_id, 'description', $app->bio );
			}
		}
		do_action( 'sv_p2_instructor_approved', (int) $app->user_id, (int) $app_id );
		do_action( 'sv_p2_instructor_application_reviewed', (int) $app->user_id, (int) $app_id, 'approved' );
	}

	// ---------------------------------------------------------------------
	// Password policy + expiry
	// ---------------------------------------------------------------------

	/** Validate a password against the policy. Returns WP_Error or null. */
	public static function validate_password_policy( $password ) {
		$password = (string) $password;
		$min = max( 1, (int) self::s( 'password_min_length', 8 ) );
		if ( strlen( $password ) < $min ) {
			return new WP_Error( 'sv_password_short', sprintf(
				/* translators: %d: minimum length */
				__( 'Your password must be at least %d characters long.', 'skillzversity-lms' ),
				$min
			) );
		}
		if ( self::sb( 'password_strong', false ) ) {
			$missing = array();
			if ( ! preg_match( '/[A-Z]/', $password ) ) {
				$missing[] = __( 'an uppercase letter', 'skillzversity-lms' );
			}
			if ( ! preg_match( '/[a-z]/', $password ) ) {
				$missing[] = __( 'a lowercase letter', 'skillzversity-lms' );
			}
			if ( ! preg_match( '/[0-9]/', $password ) ) {
				$missing[] = __( 'a number', 'skillzversity-lms' );
			}
			if ( ! preg_match( '/[^A-Za-z0-9]/', $password ) ) {
				$missing[] = __( 'a symbol (e.g. !@#)', 'skillzversity-lms' );
			}
			if ( $missing ) {
				return new WP_Error( 'sv_password_weak', sprintf(
					/* translators: %s: list of missing character types */
					__( 'Your password needs %s.', 'skillzversity-lms' ),
					implode( ', ', $missing )
				) );
			}
		}
		return null;
	}

	public static function password_policy_registration( $errors, $sanitized_user_login, $user_email ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- registration nonce verified by core.
		if ( isset( $_POST['user_pass'] ) && '' !== (string) $_POST['user_pass'] ) {
			$check = self::validate_password_policy( sanitize_text_field( wp_unslash( $_POST['user_pass'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			if ( is_wp_error( $check ) ) {
				$errors->add( $check->get_error_code(), $check->get_error_message() );
			}
		}
		return $errors;
	}

	public static function password_policy_reset( $errors, $user ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- reset nonce verified by core.
		if ( isset( $_POST['pass1'] ) && '' !== (string) $_POST['pass1'] ) {
			$check = self::validate_password_policy( sanitize_text_field( wp_unslash( $_POST['pass1'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			if ( is_wp_error( $check ) ) {
				$errors->add( $check->get_error_code(), $check->get_error_message() );
			}
		}
		return $errors;
	}

	public static function password_policy_profile( $errors, $update, $user ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- profile nonce verified by core.
		if ( isset( $_POST['pass1'] ) && '' !== (string) $_POST['pass1'] ) {
			$check = self::validate_password_policy( sanitize_text_field( wp_unslash( $_POST['pass1'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			if ( is_wp_error( $check ) ) {
				$errors->add( $check->get_error_code(), $check->get_error_message() );
			}
		}
	}

	public static function stamp_password_changed( $user, $new_pass = '' ) {
		if ( $user && isset( $user->ID ) ) {
			update_user_meta( (int) $user->ID, 'sv_password_changed_at', time() );
		}
	}

	public static function stamp_password_changed_profile( $user_id, $old_user_data = null ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- profile nonce verified by core.
		if ( isset( $_POST['pass1'] ) && '' !== (string) $_POST['pass1'] ) {
			update_user_meta( (int) $user_id, 'sv_password_changed_at', time() );
		}
	}

	public static function stamp_password_changed_register( $user_id ) {
		update_user_meta( (int) $user_id, 'sv_password_changed_at', time() );
	}

	/** True when the user's password is older than the expiry window. */
	public static function password_expired( $user_id ) {
		$days = (int) self::s( 'password_expiry_days', 0 );
		if ( $days <= 0 ) {
			return false;
		}
		$changed = (int) get_user_meta( (int) $user_id, 'sv_password_changed_at', true );
		if ( ! $changed ) {
			// Legacy account with no stamp: start the clock now instead of
			// locking the user out on first login after enabling expiry.
			update_user_meta( (int) $user_id, 'sv_password_changed_at', time() );
			return false;
		}
		return time() > $changed + $days * DAY_IN_SECONDS;
	}

	public static function check_password_expiry_on_login( $user_login, $user ) {
		if ( ! $user || ! isset( $user->ID ) ) {
			return;
		}
		if ( self::is_social_login( (int) $user->ID ) ) {
			// Provider-authenticated sign-in (Google/Facebook): password
			// verification does not apply (Chris, 2026-12-15).
			return;
		}
		if ( self::password_expired( $user->ID ) ) {
			wp_logout();
			wp_safe_redirect( add_query_arg( 'sv_notice', 'password_expired', wp_lostpassword_url() ) );
			exit;
		}
	}

	/**
	 * True for a Google/Facebook sign-in in progress, or an account
	 * created via a provider that never set a usable WP password.
	 */
	private static function is_social_login( $user_id ) {
		if ( ! empty( $GLOBALS['sv_social_login_in_progress'] ) ) {
			return true;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing flags; OAuth state is validated by sv-social-auth.
		if ( isset( $_GET['sv_social'] ) && ( isset( $_GET['code'] ) || isset( $_GET['state'] ) ) ) {
			return true;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- routing flag only; sv-social-auth verifies its nonce + pending token.
		if ( isset( $_POST['action'] ) && 'sv_social_complete_email' === (string) $_POST['action'] ) {
			return true;
		}
		$user_id = (int) $user_id;
		if ( ! $user_id ) {
			return false;
		}
		if ( '' === (string) get_user_meta( $user_id, 'sv_social_registered_via', true ) ) {
			return false;
		}
		return 1 !== (int) get_user_meta( $user_id, 'sv_social_password_set', true );
	}
}
