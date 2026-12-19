<?php
/**
 * REST API: sv-lms/v1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_REST {

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	public static function register_routes() {
		$ns = 'sv-lms/v1';

		register_rest_route( $ns, '/courses', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'list_courses' ),
			'permission_callback' => '__return_true',
			'args'                => array(
				'search'   => array( 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ),
				'category' => array( 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ),
				'per_page' => array( 'type' => 'integer', 'sanitize_callback' => 'absint' ),
				'page'     => array( 'type' => 'integer', 'sanitize_callback' => 'absint' ),
			),
		) );

		register_rest_route( $ns, '/courses/(?P<id>\d+)', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'get_course' ),
			'permission_callback' => '__return_true',
			'args'                => array( 'id' => array( 'sanitize_callback' => 'absint' ) ),
		) );

		register_rest_route( $ns, '/enroll', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'enroll' ),
			'permission_callback' => array( __CLASS__, 'require_login' ),
			'args'                => array( 'course_id' => array( 'required' => true, 'sanitize_callback' => 'absint' ) ),
		) );

		register_rest_route( $ns, '/progress/complete', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'progress_complete' ),
			'permission_callback' => array( __CLASS__, 'require_login' ),
			'args'                => array( 'item_id' => array( 'required' => true, 'sanitize_callback' => 'absint' ) ),
		) );

		register_rest_route( $ns, '/quiz/submit', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'quiz_submit' ),
			'permission_callback' => array( __CLASS__, 'require_login' ),
			'args'                => array(
				'quiz_id' => array( 'required' => true, 'sanitize_callback' => 'absint' ),
				'answers' => array( 'type' => 'object' ),
				'submission_token' => array( 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ),
			),
		) );

		register_rest_route( $ns, '/my-courses', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'my_courses' ),
			'permission_callback' => array( __CLASS__, 'require_login' ),
		) );

		register_rest_route( $ns, '/ai/tutor', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'ai_tutor' ),
			'permission_callback' => array( __CLASS__, 'require_login' ),
			'args'                => array(
				'lesson_id' => array( 'required' => true, 'sanitize_callback' => 'absint' ),
				'question'  => array( 'required' => true, 'sanitize_callback' => 'sanitize_textarea_field' ),
			),
		) );

		register_rest_route( $ns, '/ai/summarize', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'ai_summarize' ),
			'permission_callback' => array( __CLASS__, 'require_login' ),
			'args'                => array(
				'lesson_id' => array( 'required' => true, 'sanitize_callback' => 'absint' ),
				'mode'      => array( 'type' => 'string', 'sanitize_callback' => 'sanitize_key' ),
			),
		) );

		register_rest_route( $ns, '/ai/quiz-generate', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'ai_quiz_generate' ),
			'permission_callback' => array( __CLASS__, 'require_instructor' ),
			'args'                => array(
				'lesson_id'   => array( 'sanitize_callback' => 'absint' ),
				'lesson_text' => array( 'sanitize_callback' => 'sanitize_textarea_field' ),
				'count'       => array( 'sanitize_callback' => 'absint' ),
			),
		) );

		register_rest_route( $ns, '/ai/outline', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'ai_outline' ),
			'permission_callback' => array( __CLASS__, 'require_instructor' ),
			'args'                => array(
				'topic' => array( 'required' => true, 'sanitize_callback' => 'sanitize_text_field' ),
				'level' => array( 'sanitize_callback' => 'sanitize_text_field' ),
			),
		) );

		register_rest_route( $ns, '/certificates/(?P<code>[A-Za-z0-9-]+)', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'verify_certificate' ),
			'permission_callback' => '__return_true',
		) );
	}

	public static function require_login() {
		return is_user_logged_in() ? true : new WP_Error( 'sv_rest_forbidden', __( 'Login required.', 'skillzversity-lms' ), array( 'status' => 401 ) );
	}

	public static function require_instructor() {
		if ( ! is_user_logged_in() ) {
			return new WP_Error( 'sv_rest_forbidden', __( 'Login required.', 'skillzversity-lms' ), array( 'status' => 401 ) );
		}
		return current_user_can( 'sv_manage_courses' ) ? true : new WP_Error( 'sv_rest_forbidden', __( 'Instructor access required.', 'skillzversity-lms' ), array( 'status' => 403 ) );
	}

	private static function course_payload( $course, $include_curriculum = false ) {
		$user_id  = get_current_user_id();
		$terms    = wp_get_post_terms( $course->ID, 'sv_course_category', array( 'fields' => 'names' ) );
		$payload  = array(
			'id'            => $course->ID,
			'title'         => $course->post_title,
			'slug'          => $course->post_name,
			'excerpt'       => get_the_excerpt( $course ),
			'short_desc'    => get_post_meta( $course->ID, '_sv_short_desc', true ),
			'thumbnail'     => get_the_post_thumbnail_url( $course, 'large' ) ?: '',
			'permalink'     => get_permalink( $course ),
			'learn_url'     => SV_LMS::learn_url( $course->ID ),
			'price_type'    => SV_Enrollment::price_type( $course->ID ),
			'price_html'    => SV_WooCommerce::price_text( $course->ID ),
			'product_id'    => SV_Enrollment::product_id( $course->ID ),
			'buy_url'       => SV_WooCommerce::buy_url( $course->ID ),
			'level'         => SV_Shortcodes::level_label( get_post_meta( $course->ID, '_sv_level', true ) ),
			'instructor_id' => SV_CPT::instructor_id( $course->ID ),
			'instructor'    => get_the_author_meta( 'display_name', SV_CPT::instructor_id( $course->ID ) ),
			'categories'    => is_wp_error( $terms ) ? array() : $terms,
			'lesson_count'  => SV_CPT::course_item_count( $course->ID ),
			'students'      => SV_Enrollment::student_count( $course->ID ),
			'enrolled'      => $user_id ? SV_Enrollment::is_enrolled( $user_id, $course->ID ) : false,
			'progress'      => $user_id ? SV_Progress::course_percent( $user_id, $course->ID ) : 0,
		);
		if ( $include_curriculum ) {
			$payload['content']         = apply_filters( 'the_content', $course->post_content );
			$payload['what_you_learn']  = self::lines_to_array( get_post_meta( $course->ID, '_sv_what_you_learn', true ) );
			$payload['requirements']    = self::lines_to_array( get_post_meta( $course->ID, '_sv_requirements', true ) );
			$curriculum = array();
			foreach ( SV_CPT::get_curriculum( $course->ID ) as $topic ) {
				$items = array();
				foreach ( $topic['items'] as $item ) {
					$items[] = array(
						'type'     => $item['type'],
						'id'       => $item['id'],
						'title'    => get_the_title( $item['id'] ),
						'duration' => (int) get_post_meta( $item['id'], '_sv_duration', true ),
					);
				}
				$curriculum[] = array( 'id' => $topic['id'], 'title' => $topic['title'], 'items' => $items );
			}
			$payload['curriculum'] = $curriculum;
		}
		return $payload;
	}

	private static function lines_to_array( $text ) {
		if ( ! is_string( $text ) || trim( $text ) === '' ) {
			return array();
		}
		return array_values( array_filter( array_map( 'trim', preg_split( '/\r\n|\r|\n/', $text ) ) ) );
	}

	public static function list_courses( $request ) {
		$args = array(
			'post_type'      => 'sv_course',
			'post_status'    => 'publish',
			'posts_per_page' => min( 50, max( 1, (int) ( $request['per_page'] ?: 12 ) ) ),
			'paged'          => max( 1, (int) ( $request['page'] ?: 1 ) ),
		);
		if ( ! empty( $request['search'] ) ) {
			$args['s'] = $request['search'];
		}
		if ( ! empty( $request['category'] ) ) {
			$args['tax_query'] = array( array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
				'taxonomy' => 'sv_course_category',
				'field'    => 'slug',
				'terms'    => $request['category'],
			) );
		}
		$query = new WP_Query( $args );
		$items = array();
		foreach ( $query->posts as $course ) {
			$items[] = self::course_payload( $course );
		}
		return rest_ensure_response( array(
			'courses' => $items,
			'total'   => (int) $query->found_posts,
			'pages'   => (int) $query->max_num_pages,
		) );
	}

	public static function get_course( $request ) {
		$course = get_post( (int) $request['id'] );
		if ( ! $course || $course->post_type !== 'sv_course' || $course->post_status !== 'publish' ) {
			return new WP_Error( 'sv_not_found', __( 'Course not found.', 'skillzversity-lms' ), array( 'status' => 404 ) );
		}
		return rest_ensure_response( self::course_payload( $course, true ) );
	}

	public static function enroll( $request ) {
		$course_id = (int) $request['course_id'];
		$result = SV_Enrollment::enroll_free_course( get_current_user_id(), $course_id );
		if ( is_wp_error( $result ) ) {
			$result->add_data( array( 'status' => 400 ) );
			return $result;
		}
		return rest_ensure_response( array(
			'enrolled'  => true,
			'learn_url' => SV_LMS::learn_url( $course_id ),
		) );
	}

	public static function progress_complete( $request ) {
		$result = SV_Progress::mark_complete( get_current_user_id(), (int) $request['item_id'] );
		if ( is_wp_error( $result ) ) {
			$result->add_data( array( 'status' => 403 ) );
			return $result;
		}
		return rest_ensure_response( $result );
	}

	public static function quiz_submit( $request ) {
		$answers = $request['answers'];
		$clean = array();
		if ( is_array( $answers ) ) {
			$sanitize = function ( $value ) use ( &$sanitize ) {
				if ( is_array( $value ) ) {
					return array_map( $sanitize, $value );
				}
				return is_scalar( $value ) ? sanitize_textarea_field( (string) $value ) : '';
			};
			foreach ( $answers as $qid => $value ) {
				$clean[ sanitize_key( $qid ) ] = $sanitize( $value );
			}
		}
		$result = SV_Quiz::submit( get_current_user_id(), (int) $request['quiz_id'], $clean, (string) ( $request['submission_token'] ?? '' ) );
		if ( is_wp_error( $result ) ) {
			$result->add_data( array( 'status' => 403 ) );
			return $result;
		}
		return rest_ensure_response( $result );
	}

	public static function my_courses( $request ) {
		$user_id = get_current_user_id();
		$items = array();
		foreach ( SV_Enrollment::my_courses( $user_id ) as $row ) {
			$course = get_post( $row->course_id );
			if ( ! $course ) {
				continue;
			}
			$payload = self::course_payload( $course );
			$payload['status']      = $row->status;
			$payload['enrolled_at'] = $row->enrolled_at;
			$cert = SV_Certificates::get_for_user_course( $user_id, $row->course_id );
			$payload['certificate'] = $cert ? array( 'code' => $cert->cert_code, 'url' => SV_Certificates::url( $cert->cert_code ) ) : null;
			$items[] = $payload;
		}
		return rest_ensure_response( array( 'courses' => $items ) );
	}

	public static function ai_tutor( $request ) {
		$lesson_id = (int) $request['lesson_id'];
		if ( ! SV_Enrollment::can_access_item( get_current_user_id(), $lesson_id ) ) {
			return new WP_Error( 'sv_not_enrolled', __( 'Enroll to use AI help for this lesson.', 'skillzversity-lms' ), array( 'status' => 403 ) );
		}
		$answer = SV_AI::tutor_answer( $lesson_id, $request['question'], get_current_user_id() );
		if ( is_wp_error( $answer ) ) {
			$answer->add_data( array( 'status' => 503 ) );
			return $answer;
		}
		return rest_ensure_response( array( 'answer' => $answer ) );
	}

	public static function ai_summarize( $request ) {
		$lesson_id = (int) $request['lesson_id'];
		if ( ! SV_Enrollment::can_access_item( get_current_user_id(), $lesson_id ) ) {
			return new WP_Error( 'sv_not_enrolled', __( 'Enroll to use AI summaries for this lesson.', 'skillzversity-lms' ), array( 'status' => 403 ) );
		}
		$mode = $request['mode'] === 'explain' ? 'explain' : 'summary';
		$text = $mode === 'explain'
			? SV_AI::explain_simpler( $lesson_id, get_current_user_id() )
			: SV_AI::summarize( $lesson_id, get_current_user_id() );
		if ( is_wp_error( $text ) ) {
			$text->add_data( array( 'status' => 503 ) );
			return $text;
		}
		return rest_ensure_response( array( 'mode' => $mode, 'text' => $text ) );
	}

	public static function ai_quiz_generate( $request ) {
		$text = (string) ( $request['lesson_text'] ?? '' );
		if ( ! empty( $request['lesson_id'] ) ) {
			// D-6 (QA 2026-12-18): an instructor may only generate from
			// their own lessons. The route cap (sv_manage_courses) is
			// global, so check course ownership before reading content.
			$lesson = get_post( (int) $request['lesson_id'] );
			if ( ! $lesson || 'sv_lesson' !== $lesson->post_type ) {
				return new WP_Error( 'sv_lesson_not_found', __( 'Lesson not found.', 'skillzversity-lms' ), array( 'status' => 404 ) );
			}
			$course_id = SV_CPT::item_course_id( $lesson->ID );
			if ( $course_id ) {
				$can = class_exists( 'SV_Replica_Core' )
					? SV_Replica_Core::can_manage_course( $course_id, get_current_user_id() )
					: SV_P2B_Core::can_manage_course( get_current_user_id(), $course_id );
			} else {
				$can = (int) $lesson->post_author === get_current_user_id() || current_user_can( 'manage_options' );
			}
			if ( ! $can ) {
				return new WP_Error( 'sv_not_your_lesson', __( 'You can only generate quizzes from your own lessons.', 'skillzversity-lms' ), array( 'status' => 403 ) );
			}
			if ( $text === '' ) {
				$text = $lesson->post_title . "\n" . wp_strip_all_tags( $lesson->post_content );
			}
		}
		if ( trim( $text ) === '' ) {
			return new WP_Error( 'sv_no_text', __( 'Provide lesson text or a lesson ID.', 'skillzversity-lms' ), array( 'status' => 400 ) );
		}
		$questions = SV_AI::generate_quiz( $text, (int) ( $request['count'] ?: 5 ), get_current_user_id() );
		if ( is_wp_error( $questions ) ) {
			$questions->add_data( array( 'status' => 503 ) );
			return $questions;
		}
		return rest_ensure_response( array( 'questions' => $questions ) );
	}

	public static function ai_outline( $request ) {
		$outline = SV_AI::course_outline( $request['topic'], (string) ( $request['level'] ?? 'beginner' ), get_current_user_id() );
		if ( is_wp_error( $outline ) ) {
			$outline->add_data( array( 'status' => 503 ) );
			return $outline;
		}
		return rest_ensure_response( array( 'outline' => $outline ) );
	}

	public static function verify_certificate( $request ) {
		$cert = SV_Certificates::get_by_code( $request['code'] );
		if ( ! $cert ) {
			return new WP_Error( 'sv_not_found', __( 'Certificate not found.', 'skillzversity-lms' ), array( 'status' => 404 ) );
		}
		$user   = get_userdata( $cert->user_id );
		$course = get_post( $cert->course_id );
		return rest_ensure_response( array(
			'valid'      => true,
			'code'       => $cert->cert_code,
			'student'    => $user ? $user->display_name : '',
			'course'     => $course ? $course->post_title : '',
			'issued_at'  => $cert->issued_at,
			'url'        => SV_Certificates::url( $cert->cert_code ),
		) );
	}
}
