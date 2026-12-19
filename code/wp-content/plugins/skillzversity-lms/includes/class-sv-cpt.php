<?php
/**
 * Custom post types, taxonomy and curriculum helpers.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_CPT {

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_post_types' ) );
		add_action( 'init', array( __CLASS__, 'register_taxonomies' ) );
		add_filter( 'map_meta_cap', array( __CLASS__, 'map_meta_caps' ), 10, 4 );
	}

	/** Course permalink base from settings (Advanced → Base Permalink). */
	public static function course_base() {
		$base = class_exists( 'SV_Settings' ) ? sanitize_title( (string) SV_Settings::get( 'course_base', 'courses' ) ) : 'courses';
		return '' !== $base ? $base : 'courses';
	}

	public static function register_post_types() {
		register_post_type( 'sv_course', array(
			'labels'        => array(
				'name'               => __( 'Courses', 'skillzversity-lms' ),
				'singular_name'      => __( 'Course', 'skillzversity-lms' ),
				'add_new'            => __( 'Add New Course', 'skillzversity-lms' ),
				'add_new_item'       => __( 'Add New Course', 'skillzversity-lms' ),
				'edit_item'          => __( 'Edit Course', 'skillzversity-lms' ),
				'new_item'           => __( 'New Course', 'skillzversity-lms' ),
				'view_item'          => __( 'View Course', 'skillzversity-lms' ),
				'search_items'       => __( 'Search Courses', 'skillzversity-lms' ),
				'not_found'          => __( 'No courses found', 'skillzversity-lms' ),
				'menu_name'          => __( 'Courses', 'skillzversity-lms' ),
			),
			'public'        => true,
			'has_archive'   => true,
			'show_in_rest'  => true,
			'menu_icon'     => 'dashicons-welcome-learn-more',
			'show_in_menu'  => false,
			'rewrite'       => array( 'slug' => self::course_base(), 'with_front' => false ),
			'supports'      => array( 'title', 'editor', 'excerpt', 'thumbnail', 'author', 'revisions' ),
			'capability_type' => 'post',
			'map_meta_cap'  => true,
		) );

		register_post_type( 'sv_lesson', array(
			'labels'        => array(
				'name'          => __( 'Lessons', 'skillzversity-lms' ),
				'singular_name' => __( 'Lesson', 'skillzversity-lms' ),
				'add_new_item'  => __( 'Add New Lesson', 'skillzversity-lms' ),
				'edit_item'     => __( 'Edit Lesson', 'skillzversity-lms' ),
				'menu_name'     => __( 'Lessons', 'skillzversity-lms' ),
			),
			'public'        => false,
			'show_ui'       => true,
			// D-1 (QA 2026-12-18): lessons/quizzes are paid content. Core
			// REST (wp/v2) would serve post_content to anonymous callers,
			// bypassing enrollment. The sv-lms/v1 routes are the API.
			'show_in_rest'  => false,
			'show_in_menu'  => false,
			'supports'      => array( 'title', 'editor', 'author', 'thumbnail' ),
			'capability_type' => 'post',
			'map_meta_cap'  => true,
		) );

		register_post_type( 'sv_quiz', array(
			'labels'        => array(
				'name'          => __( 'Quizzes', 'skillzversity-lms' ),
				'singular_name' => __( 'Quiz', 'skillzversity-lms' ),
				'add_new_item'  => __( 'Add New Quiz', 'skillzversity-lms' ),
				'edit_item'     => __( 'Edit Quiz', 'skillzversity-lms' ),
				'menu_name'     => __( 'Quizzes', 'skillzversity-lms' ),
			),
			'public'        => false,
			'show_ui'       => true,
			// D-1 (QA 2026-12-18): lessons/quizzes are paid content. Core
			// REST (wp/v2) would serve post_content to anonymous callers,
			// bypassing enrollment. The sv-lms/v1 routes are the API.
			'show_in_rest'  => false,
			'show_in_menu'  => false,
			'supports'      => array( 'title', 'editor', 'author' ),
			'capability_type' => 'post',
			'map_meta_cap'  => true,
		) );
	}

	public static function register_taxonomies() {
		register_taxonomy( 'sv_course_category', array( 'sv_course' ), array(
			'labels'            => array(
				'name'          => __( 'Course Categories', 'skillzversity-lms' ),
				'singular_name' => __( 'Course Category', 'skillzversity-lms' ),
				'menu_name'     => __( 'Categories', 'skillzversity-lms' ),
			),
			'hierarchical'      => true,
			'public'            => true,
			'show_in_rest'      => true,
			'show_admin_column' => true,
			'capabilities'  => array(
				'manage_terms' => 'sv_manage_courses',
				'edit_terms'   => 'sv_manage_courses',
				'delete_terms' => 'sv_manage_courses',
				'assign_terms' => 'sv_manage_courses',
			),
			'rewrite'           => array( 'slug' => 'course-category', 'with_front' => false ),
		) );
	}

	/**
	 * Instructors may edit their own sv_* content; admins edit everything.
	 */
	public static function map_meta_caps( $caps, $cap, $user_id, $args ) {
		if ( ! in_array( $cap, array( 'edit_post', 'delete_post', 'publish_post' ), true ) ) {
			return $caps;
		}
		if ( empty( $args[0] ) ) {
			return $caps;
		}
		$post = get_post( $args[0] );
		if ( ! $post || ! in_array( $post->post_type, array( 'sv_course', 'sv_lesson', 'sv_quiz' ), true ) ) {
			return $caps;
		}
		if ( user_can( $user_id, 'manage_options' ) ) {
			return array( 'manage_options' );
		}
		if ( user_can( $user_id, 'sv_manage_all_courses' ) ) {
			return array( 'sv_manage_courses' );
		}
		if ( user_can( $user_id, 'sv_manage_courses' ) ) {
			// Own content only (or content belonging to a course they instruct).
			$owner = (int) $post->post_author;
			if ( $post->post_type !== 'sv_course' ) {
				$course_id = (int) get_post_meta( $post->ID, '_sv_course_id', true );
				if ( $course_id ) {
					$owner = (int) get_post_meta( $course_id, '_sv_instructor_id', true );
					if ( ! $owner ) {
						$owner = (int) get_post_field( 'post_author', $course_id );
					}
				}
			} else {
				$instructor = (int) get_post_meta( $post->ID, '_sv_instructor_id', true );
				if ( $instructor ) {
					$owner = $instructor;
				}
			}
			if ( $owner === (int) $user_id ) {
				return array( 'sv_manage_courses' );
			}
			return array( 'do_not_allow' );
		}
		return $caps;
	}

	// ---------------------------------------------------------------------
	// Curriculum helpers
	// ---------------------------------------------------------------------

	/** @return array<int,array{id:string,title:string,items:array}> */
	public static function get_curriculum( $course_id ) {
		$raw = get_post_meta( $course_id, '_sv_curriculum', true );
		if ( is_array( $raw ) ) {
			return self::sanitize_curriculum( $raw );
		}
		if ( is_string( $raw ) && $raw !== '' ) {
			$decoded = json_decode( $raw, true );
			if ( is_array( $decoded ) ) {
				return self::sanitize_curriculum( $decoded );
			}
		}
		return array();
	}

	public static function save_curriculum( $course_id, $curriculum ) {
		$clean = self::sanitize_curriculum( is_array( $curriculum ) ? $curriculum : array() );
		update_post_meta( $course_id, '_sv_curriculum', wp_json_encode( $clean ) );
		foreach ( $clean as $topic ) {
			foreach ( $topic['items'] as $item ) {
				update_post_meta( $item['id'], '_sv_course_id', (int) $course_id );
			}
		}
		return $clean;
	}

	public static function sanitize_curriculum( $curriculum ) {
		$out = array();
		foreach ( (array) $curriculum as $topic ) {
			if ( ! is_array( $topic ) ) {
				continue;
			}
			$items = array();
			foreach ( (array) ( $topic['items'] ?? array() ) as $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				$type = in_array( $item['type'] ?? 'lesson', array( 'lesson', 'quiz', 'assignment', 'live' ), true ) ? $item['type'] : 'lesson';
				$id   = absint( $item['id'] ?? 0 );
				if ( ! $id ) {
					continue;
				}
				$items[] = array( 'type' => $type, 'id' => $id );
			}
			$out[] = array(
				'id'      => sanitize_key( $topic['id'] ?? wp_generate_uuid4() ),
				'title'   => sanitize_text_field( $topic['title'] ?? '' ),
				'summary' => sanitize_textarea_field( $topic['summary'] ?? '' ),
				'items'   => $items,
			);
		}
		return $out;
	}

	/** Flat ordered list of item IDs in a course. */
	public static function course_item_ids( $course_id ) {
		$ids = array();
		foreach ( self::get_curriculum( $course_id ) as $topic ) {
			foreach ( $topic['items'] as $item ) {
				$ids[] = $item['id'];
			}
		}
		return $ids;
	}

	public static function course_item_count( $course_id ) {
		return count( self::course_item_ids( $course_id ) );
	}

	public static function item_course_id( $item_id ) {
		$course_id = (int) get_post_meta( $item_id, '_sv_course_id', true );
		if ( $course_id ) {
			return $course_id;
		}
		return 0;
	}

	public static function instructor_id( $course_id ) {
		$id = (int) get_post_meta( $course_id, '_sv_instructor_id', true );
		if ( ! $id ) {
			$id = (int) get_post_field( 'post_author', $course_id );
		}
		return $id;
	}

	public static function is_course_instructor( $user_id, $course_id ) {
		if ( ! $user_id ) {
			return false;
		}
		if ( user_can( $user_id, 'manage_options' ) ) {
			return true;
		}
		return self::instructor_id( $course_id ) === (int) $user_id;
	}

	/** Sanitized quiz questions from meta. */
	public static function get_questions( $quiz_id ) {
		$raw = get_post_meta( $quiz_id, '_sv_questions', true );
		if ( is_string( $raw ) && $raw !== '' ) {
			$decoded = json_decode( $raw, true );
			$raw = is_array( $decoded ) ? $decoded : array();
		}
		if ( ! is_array( $raw ) ) {
			return array();
		}
		return self::sanitize_questions( $raw );
	}

	public static function sanitize_questions( $questions ) {
		if ( class_exists( 'SV_Replica_Quiz' ) ) {
			return SV_Replica_Quiz::sanitize_questions( $questions );
		}
		$out = array();
		foreach ( (array) $questions as $q ) {
			if ( ! is_array( $q ) ) {
				continue;
			}
			$type = in_array( $q['type'] ?? 'mcq', array( 'mcq', 'truefalse', 'short' ), true ) ? $q['type'] : 'mcq';
			$options = array();
			foreach ( (array) ( $q['options'] ?? array() ) as $opt ) {
				$options[] = sanitize_text_field( $opt );
			}
			$answer = $q['answer'] ?? '';
			if ( $type === 'mcq' ) {
				$answer = absint( $answer );
			} elseif ( $type === 'truefalse' ) {
				$answer = ( $answer === true || $answer === 'true' || $answer === 1 || $answer === '1' );
			} else {
				$answer = sanitize_textarea_field( (string) $answer );
			}
			$out[] = array(
				'id'          => sanitize_key( $q['id'] ?? wp_generate_uuid4() ),
				'type'        => $type,
				'question'    => sanitize_textarea_field( $q['question'] ?? '' ),
				'options'     => $options,
				'answer'      => $answer,
				'points'      => max( 1, absint( $q['points'] ?? 1 ) ),
				'explanation' => sanitize_textarea_field( $q['explanation'] ?? '' ),
			);
		}
		return $out;
	}
}
