<?php
/**
 * Main plugin class: wiring, assets, rewrites, virtual pages, access guard.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_LMS {

	private static $instance = null;

	public static function instance() {
		if ( self::$instance === null ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		SV_CPT::init();
		SV_Enrollment::init();
		SV_Progress::init();
		SV_Quiz::init();
		SV_WooCommerce::init();
		SV_REST::init();
		SV_Chat::init();
		SV_Shortcodes::init();
		SV_Admin::init();

		add_action( 'init', array( __CLASS__, 'add_rewrite_rules' ) );
		add_filter( 'query_vars', array( __CLASS__, 'query_vars' ) );
		add_action( 'template_redirect', array( __CLASS__, 'virtual_pages' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_assets' ) );
		add_filter( 'the_content', array( __CLASS__, 'course_content_filter' ) );
		add_action( 'template_redirect', array( __CLASS__, 'guard_item_access' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_upgrade' ) );
	}

	public static function maybe_upgrade() {
		if ( get_option( 'sv_lms_version' ) !== SV_LMS_VERSION ) {
			SV_DB::create_tables();
			SV_DB::add_roles_and_caps();
			update_option( 'sv_lms_version', SV_LMS_VERSION );
		}
	}

	public static function register_assets() {
		wp_register_style( 'sv-lms', SV_LMS_URL . 'assets/css/sv-lms.css', array(), SV_LMS_VERSION . '.' . filemtime( SV_LMS_DIR . 'assets/css/sv-lms.css' ) );
		wp_register_script( 'sv-lms', SV_LMS_URL . 'assets/js/sv-lms.js', array(), SV_LMS_VERSION, true );
		wp_localize_script( 'sv-lms', 'svLms', array(
			'restUrl'   => esc_url_raw( rest_url( 'sv-lms/v1/' ) ),
			'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
			'nonce'     => wp_create_nonce( 'wp_rest' ),
			'ajaxNonce' => wp_create_nonce( 'sv_lms_nonce' ),
			'loginUrl'  => wp_login_url(),
			'i18n'      => array(
				'aiUnavailable' => __( 'AI is unavailable right now.', 'skillzversity-lms' ),
				'loading'       => __( 'Loading…', 'skillzversity-lms' ),
				'enrolled'      => __( 'Enrolled! Opening your course…', 'skillzversity-lms' ),
				'passed'        => __( '🎉 You passed!', 'skillzversity-lms' ),
				'failed'        => __( 'Not passed yet — review the feedback and try again.', 'skillzversity-lms' ),
				'pendingReview' => __( 'Submitted. Short answers are awaiting review.', 'skillzversity-lms' ),
				'correct'       => __( 'Correct', 'skillzversity-lms' ),
				'incorrect'     => __( 'Not quite', 'skillzversity-lms' ),
			),
		) );
	}

	/** Lesson (player) permalink base from settings. */
	public static function lesson_base() {
		$base = class_exists( 'SV_Settings' ) ? sanitize_title( (string) SV_Settings::get( 'lesson_base', 'learn' ) ) : 'learn';
		return '' !== $base ? $base : 'learn';
	}

	/** Quiz permalink base from settings. */
	public static function quiz_base() {
		$base = class_exists( 'SV_Settings' ) ? sanitize_title( (string) SV_Settings::get( 'quiz_base', 'quiz' ) ) : 'quiz';
		return '' !== $base ? $base : 'quiz';
	}

	public static function add_rewrite_rules() {
		$lesson_base = self::lesson_base();
		add_rewrite_rule( '^' . $lesson_base . '/([^/]+)/?$', 'index.php?sv_learn=1&sv_course_slug=$matches[1]', 'top' );
		if ( 'learn' !== $lesson_base ) {
			// Keep legacy /learn/ links working after a base change.
			add_rewrite_rule( '^learn/([^/]+)/?$', 'index.php?sv_learn=1&sv_course_slug=$matches[1]', 'top' );
		}
		add_rewrite_rule( '^' . self::quiz_base() . '/([^/]+)/?$', 'index.php?sv_quiz_page=1&sv_quiz_slug=$matches[1]', 'top' );
		add_rewrite_rule( '^certificate/([^/]+)/?$', 'index.php?sv_certificate_page=1&sv_cert_code=$matches[1]', 'top' );
	}

	public static function query_vars( $vars ) {
		$vars[] = 'sv_learn';
		$vars[] = 'sv_course_slug';
		$vars[] = 'sv_quiz_page';
		$vars[] = 'sv_quiz_slug';
		$vars[] = 'sv_certificate_page';
		$vars[] = 'sv_cert_code';
		return $vars;
	}

	public static function learn_url( $course_id ) {
		$slug = get_post_field( 'post_name', $course_id );
		return $slug ? home_url( '/' . self::lesson_base() . '/' . $slug . '/' ) : home_url( '/' );
	}

	/** Direct quiz URL: /{quiz_base}/{quiz-slug}/ (player with the quiz open). */
	public static function quiz_url( $quiz_id ) {
		$slug = get_post_field( 'post_name', $quiz_id );
		return $slug ? home_url( '/' . self::quiz_base() . '/' . $slug . '/' ) : home_url( '/' );
	}

	/**
	 * Strict completion: bounce a locked ?item= deep-link to the first
	 * incomplete item with a notice. Runs before any output.
	 */
	private static function strict_redirect( $course ) {
		if ( ! is_user_logged_in() || ! SV_Progress::is_strict() ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation param.
		$item_id = isset( $_GET['item'] ) ? absint( $_GET['item'] ) : 0;
		if ( ! $item_id ) {
			return;
		}
		$user_id = get_current_user_id();
		if ( ! SV_Enrollment::can_access_item( $user_id, $item_id ) ) {
			return; // The player shows the enrol card instead.
		}
		if ( SV_Progress::is_item_locked( $user_id, $course->ID, $item_id ) ) {
			$first = SV_Progress::first_incomplete_item( $user_id, $course->ID );
			$target = add_query_arg( array( 'item' => $first, 'sv_notice' => 'locked' ), self::learn_url( $course->ID ) );
			wp_safe_redirect( $target );
			exit;
		}
	}

	/** Serve /{lesson_base}/{slug}/, /{quiz_base}/{slug}/ and /certificate/{code}/ via plugin templates. */
	public static function virtual_pages() {
		global $wp_query;
		if ( get_query_var( 'sv_quiz_page' ) ) {
			$slug = sanitize_title( get_query_var( 'sv_quiz_slug' ) );
			$found = get_posts( array(
				'post_type'      => 'sv_quiz',
				'name'           => $slug,
				'post_status'    => array( 'publish', 'draft', 'private' ),
				'posts_per_page' => 1,
			) );
			$quiz = $found ? $found[0] : null;
			$course_id = $quiz ? SV_CPT::item_course_id( $quiz->ID ) : 0;
			$course = $course_id ? get_post( $course_id ) : null;
			if ( ! $quiz || ! $course ) {
				$wp_query->set_404();
				status_header( 404 );
				return;
			}
			if ( ! is_user_logged_in() ) {
				wp_safe_redirect( wp_login_url( self::quiz_url( $quiz->ID ) ) );
				exit;
			}
			if ( ! SV_Enrollment::can_access_item( get_current_user_id(), $quiz->ID ) ) {
				wp_safe_redirect( get_permalink( $course ) );
				exit;
			}
			// Open the player on this quiz (render_learn reads ?item=).
			$_GET['item'] = $quiz->ID; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			self::strict_redirect( $course );
			$wp_query->is_404 = false;
			status_header( 200 );
			$GLOBALS['sv_current_course'] = $course;
			$GLOBALS['sv_current_quiz'] = $quiz;
			include SV_LMS_DIR . 'templates/learn.php';
			exit;
		}
		if ( get_query_var( 'sv_learn' ) ) {
			$slug = sanitize_title( get_query_var( 'sv_course_slug' ) );
			$course = get_page_by_path( $slug, OBJECT, 'sv_course' );
			if ( ! $course ) {
				$wp_query->set_404();
				status_header( 404 );
				return;
			}
			self::strict_redirect( $course );
			// Virtual page matched no posts, so WP flagged a 404 — clear it.
			$wp_query->is_404 = false;
			status_header( 200 );
			$GLOBALS['sv_current_course'] = $course;
			include SV_LMS_DIR . 'templates/learn.php';
			exit;
		}
		if ( get_query_var( 'sv_certificate_page' ) ) {
			$wp_query->is_404 = false;
			status_header( 200 );
			$GLOBALS['sv_cert_code'] = sanitize_text_field( get_query_var( 'sv_cert_code' ) );
			include SV_LMS_DIR . 'templates/certificate.php';
			exit;
		}
	}

	/**
	 * On single sv_course pages, replace content with the full landing UI —
	 * unless the active theme provides its own single-sv_course.php template,
	 * in which case the theme owns the page and content passes through.
	 */
	public static function course_content_filter( $content ) {
		if ( is_admin() || ! is_singular( 'sv_course' ) || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}
		$theme_owns_page = (bool) locate_template( 'single-sv_course.php' );
		if ( apply_filters( 'sv_lms_theme_owns_course_page', $theme_owns_page ) ) {
			return $content;
		}
		$course = get_post();
		if ( ! $course ) {
			return $content;
		}
		// The landing renders post_content through the_content itself; unhook
		// this filter while rendering to avoid infinite recursion.
		remove_filter( 'the_content', array( __CLASS__, 'course_content_filter' ) );
		$landing = SV_Shortcodes::render_course_landing( $course );
		add_filter( 'the_content', array( __CLASS__, 'course_content_filter' ) );
		return $landing;
	}

	/**
	 * Lessons/quizzes are non-public CPTs, but guard direct access + REST exposure.
	 * Lesson content is only ever rendered inside the enrolled learning player.
	 */
	public static function guard_item_access() {
		if ( is_singular( array( 'sv_lesson', 'sv_quiz' ) ) ) {
			$item_id = get_the_ID();
			if ( ! SV_Enrollment::can_access_item( get_current_user_id(), $item_id ) ) {
				$course_id = SV_CPT::item_course_id( $item_id );
				wp_safe_redirect( $course_id ? get_permalink( $course_id ) : home_url( '/' ) );
				exit;
			}
			// Enrolled users go to the player instead of a bare lesson page.
			$course_id = SV_CPT::item_course_id( $item_id );
			if ( $course_id ) {
				wp_safe_redirect( add_query_arg( 'item', $item_id, self::learn_url( $course_id ) ) );
				exit;
			}
		}
	}
}
