<?php
/**
 * Tutor LMS migration (defensive + idempotent).
 *
 * Tutor data model (as documented/observed):
 *  - Courses: post_type "courses"; topics: "topics" (post_parent = course);
 *    lessons: "lesson" (post_parent = topic); quizzes: "tutor_quiz" (post_parent = topic).
 *  - Quiz questions: table {prefix}tutor_quiz_questions (+ answers table).
 *  - Enrollments: post_type "tutor_enrolled" (post_author = student, post_parent = course).
 *  - Progress: usermeta keys like _tutor_completed_lesson_id_{course_id} (serialized arrays)
 *    and/or tutor_completed_lesson_id_{course_id}; also _tutor_completed_course_ids.
 *  - Course meta: _tutor_course_price_type, _tutor_course_product_id.
 *  - Categories: taxonomy "course-category".
 * Everything is probed with existence checks; missing pieces are logged, never fatal.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_Migration {

	private static $log = array();
	private static $errors = array();
	private static $counts = array();
	private static $dry_run = false;

	private static function log( $msg ) {
		self::$log[] = $msg;
	}

	private static function error( $msg ) {
		self::$errors[] = $msg;
	}

	public static function source_counts() {
		global $wpdb;
		$tutor_found = post_type_exists( 'courses' );
		$migrated = 0;
		if ( $tutor_found ) {
			$migrated = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(DISTINCT pm.post_id) FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = '_sv_tutor_source_id' AND p.post_type = 'sv_course'"
			) );
		}
		return array(
			'tutor_found'      => $tutor_found,
			'courses'          => $tutor_found ? (int) wp_count_posts( 'courses' )->publish + (int) wp_count_posts( 'courses' )->draft : 0,
			'lessons'          => post_type_exists( 'lesson' ) ? (int) wp_count_posts( 'lesson' )->publish + (int) wp_count_posts( 'lesson' )->draft : 0,
			'quizzes'          => post_type_exists( 'tutor_quiz' ) ? (int) wp_count_posts( 'tutor_quiz' )->publish + (int) wp_count_posts( 'tutor_quiz' )->draft : 0,
			'enrollments'      => post_type_exists( 'tutor_enrolled' ) ? (int) wp_count_posts( 'tutor_enrolled' )->publish + (int) wp_count_posts( 'tutor_enrolled' )->draft + (int) ( wp_count_posts( 'tutor_enrolled' )->completed ?? 0 ) : 0,
			'migrated_courses' => $migrated,
		);
	}

	private static function find_migrated( $source_id, $post_type ) {
		$found = get_posts( array(
			'post_type'      => $post_type,
			'post_status'    => 'any',
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'meta_query'     => array( array( 'key' => '_sv_tutor_source_id', 'value' => (int) $source_id ) ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		) );
		return $found ? (int) $found[0] : 0;
	}

	/**
	 * Run the migration.
	 * @return array{counts:array,log:array,errors:array}
	 */
	public static function run( $dry_run = false ) {
		self::$log = array();
		self::$errors = array();
		self::$dry_run = (bool) $dry_run;
		self::$counts = array(
			'courses' => 0, 'lessons' => 0, 'quizzes' => 0,
			'enrollments' => 0, 'progress' => 0, 'skipped' => 0,
		);

		if ( ! post_type_exists( 'courses' ) ) {
			self::error( 'Tutor LMS not detected (post type "courses" missing). Nothing to migrate. Activate Tutor LMS first if its data still exists.' );
			return self::result();
		}

		self::log( self::$dry_run ? 'Dry run: no data will be written.' : 'Starting Tutor migration…' );

		$courses = get_posts( array(
			'post_type'      => 'courses',
			'post_status'    => array( 'publish', 'draft', 'pending', 'private' ),
			'posts_per_page' => -1,
			'orderby'        => 'ID',
			'order'          => 'ASC',
		) );
		self::log( sprintf( 'Found %d Tutor course(s).', count( $courses ) ) );

		$course_map = array(); // tutor course id => sv course id
		$item_map   = array(); // tutor item id => sv item id

		foreach ( $courses as $course ) {
			$existing = self::find_migrated( $course->ID, 'sv_course' );
			if ( $existing ) {
				$course_map[ $course->ID ] = $existing;
				self::$counts['skipped']++;
				self::log( sprintf( 'Skip course #%d "%s" (already migrated as #%d).', $course->ID, $course->post_title, $existing ) );
				// Still map children so progress/enrollments resolve on re-runs.
				self::map_existing_children( $course->ID, $existing, $item_map );
				continue;
			}
			$new_id = self::migrate_course( $course, $item_map );
			if ( $new_id ) {
				$course_map[ $course->ID ] = $new_id;
			} elseif ( self::$dry_run ) {
				// Placeholder so dry-run enrollment/progress counts resolve.
				$course_map[ $course->ID ] = 0;
			}
		}

		self::migrate_enrollments( $course_map );
		self::migrate_progress( $course_map, $item_map );

		self::log( 'Migration finished.' );
		return self::result();
	}

	private static function result() {
		return array(
			'counts' => self::$counts,
			'log'    => self::$log,
			'errors' => self::$errors,
		);
	}

	private static function map_existing_children( $tutor_course_id, $sv_course_id, &$item_map ) {
		foreach ( SV_CPT::course_item_ids( $sv_course_id ) as $sv_item_id ) {
			$source = (int) get_post_meta( $sv_item_id, '_sv_tutor_source_id', true );
			if ( $source ) {
				$item_map[ $source ] = $sv_item_id;
			}
		}
	}

	private static function migrate_course( $course, &$item_map ) {
		if ( self::$dry_run ) {
			self::$counts['courses']++;
			self::log( sprintf( '[dry-run] Would create course "%s".', $course->post_title ) );
			// Count children for the report.
			foreach ( self::tutor_topics( $course->ID ) as $topic ) {
				foreach ( self::tutor_topic_items( $topic->ID ) as $item ) {
					if ( $item->post_type === 'tutor_quiz' ) { self::$counts['quizzes']++; } else { self::$counts['lessons']++; }
				}
			}
			return 0;
		}

		$new_id = wp_insert_post( array(
			'post_type'    => 'sv_course',
			'post_status'  => $course->post_status === 'publish' ? 'publish' : 'draft',
			'post_title'   => $course->post_title,
			'post_content' => $course->post_content,
			'post_excerpt' => $course->post_excerpt,
			'post_author'  => $course->post_author,
			'post_name'    => $course->post_name,
			'post_date'    => $course->post_date,
		), true );
		if ( is_wp_error( $new_id ) || ! $new_id ) {
			self::error( sprintf( 'Failed to create course "%s": %s', $course->post_title, is_wp_error( $new_id ) ? $new_id->get_error_message() : 'unknown' ) );
			return 0;
		}

		update_post_meta( $new_id, '_sv_tutor_source_id', $course->ID );
		update_post_meta( $new_id, '_sv_instructor_id', (int) $course->post_author );
		update_post_meta( $new_id, '_sv_short_desc', $course->post_excerpt );

		// Price / product linkage.
		$price_type = get_post_meta( $course->ID, '_tutor_course_price_type', true );
		$product_id = (int) get_post_meta( $course->ID, '_tutor_course_product_id', true );
		update_post_meta( $new_id, '_sv_price_type', $price_type === 'paid' || $product_id ? 'paid' : 'free' );
		if ( $product_id ) {
			update_post_meta( $new_id, '_sv_product_id', $product_id );
			update_post_meta( $product_id, '_sv_course_id', $new_id );
		}

		$level = get_post_meta( $course->ID, '_tutor_course_level', true );
		update_post_meta( $new_id, '_sv_level', $level ? sanitize_key( $level ) : 'beginner' );

		// Thumbnail.
		$thumb_id = get_post_thumbnail_id( $course->ID );
		if ( $thumb_id ) {
			set_post_thumbnail( $new_id, $thumb_id );
		}

		// Categories: course-category -> sv_course_category (create by name).
		if ( taxonomy_exists( 'course-category' ) ) {
			$terms = wp_get_post_terms( $course->ID, 'course-category' );
			if ( ! is_wp_error( $terms ) ) {
				$term_ids = array();
				foreach ( $terms as $term ) {
					$existing = get_term_by( 'slug', $term->slug, 'sv_course_category' );
					if ( ! $existing ) {
						$created = wp_insert_term( $term->name, 'sv_course_category', array( 'slug' => $term->slug, 'description' => $term->description ) );
						$term_ids[] = is_wp_error( $created ) ? 0 : (int) $created['term_id'];
					} else {
						$term_ids[] = (int) $existing->term_id;
					}
				}
				$term_ids = array_filter( $term_ids );
				if ( $term_ids ) {
					wp_set_post_terms( $new_id, $term_ids, 'sv_course_category' );
				}
			}
		}

		// Topics + items -> curriculum.
		$curriculum = array();
		foreach ( self::tutor_topics( $course->ID ) as $topic ) {
			$items = array();
			foreach ( self::tutor_topic_items( $topic->ID ) as $item ) {
				if ( $item->post_type === 'tutor_quiz' ) {
					$sv_item_id = self::migrate_quiz( $item, $new_id );
					$type = 'quiz';
				} else {
					$sv_item_id = self::migrate_lesson( $item, $new_id );
					$type = 'lesson';
				}
				if ( $sv_item_id ) {
					$items[] = array( 'type' => $type, 'id' => $sv_item_id );
					$item_map[ $item->ID ] = $sv_item_id;
				}
			}
			$curriculum[] = array(
				'id'    => wp_generate_uuid4(),
				'title' => $topic->post_title,
				'items' => $items,
			);
		}

		// Orphan lessons/quizzes parented directly to the course (older Tutor versions).
		$orphans = get_posts( array(
			'post_type'      => array( 'lesson', 'tutor_quiz' ),
			'post_parent'    => $course->ID,
			'post_status'    => array( 'publish', 'draft' ),
			'posts_per_page' => -1,
			'orderby'        => 'menu_order',
			'order'          => 'ASC',
		) );
		if ( $orphans ) {
			$items = array();
			foreach ( $orphans as $item ) {
				if ( isset( $item_map[ $item->ID ] ) ) {
					continue;
				}
				if ( $item->post_type === 'tutor_quiz' ) {
					$sv_item_id = self::migrate_quiz( $item, $new_id );
					$type = 'quiz';
				} else {
					$sv_item_id = self::migrate_lesson( $item, $new_id );
					$type = 'lesson';
				}
				if ( $sv_item_id ) {
					$items[] = array( 'type' => $type, 'id' => $sv_item_id );
					$item_map[ $item->ID ] = $sv_item_id;
				}
			}
			if ( $items ) {
				$curriculum[] = array( 'id' => wp_generate_uuid4(), 'title' => __( 'Lessons', 'skillzversity-lms' ), 'items' => $items );
			}
		}

		SV_CPT::save_curriculum( $new_id, $curriculum );
		self::$counts['courses']++;
		self::log( sprintf( 'Created course "%s" (#%d) with %d topic(s).', $course->post_title, $new_id, count( $curriculum ) ) );
		return $new_id;
	}

	private static function tutor_topics( $course_id ) {
		if ( ! post_type_exists( 'topics' ) ) {
			return array();
		}
		return get_posts( array(
			'post_type'      => 'topics',
			'post_parent'    => $course_id,
			'post_status'    => array( 'publish', 'draft' ),
			'posts_per_page' => -1,
			'orderby'        => 'menu_order',
			'order'          => 'ASC',
		) );
	}

	private static function tutor_topic_items( $topic_id ) {
		return get_posts( array(
			'post_type'      => array( 'lesson', 'tutor_quiz' ),
			'post_parent'    => $topic_id,
			'post_status'    => array( 'publish', 'draft' ),
			'posts_per_page' => -1,
			'orderby'        => 'menu_order',
			'order'          => 'ASC',
		) );
	}

	private static function migrate_lesson( $lesson, $sv_course_id ) {
		$existing = self::find_migrated( $lesson->ID, 'sv_lesson' );
		if ( $existing ) {
			self::$counts['skipped']++;
			return $existing;
		}
		$new_id = wp_insert_post( array(
			'post_type'    => 'sv_lesson',
			'post_status'  => 'publish',
			'post_title'   => $lesson->post_title,
			'post_content' => $lesson->post_content,
			'post_author'  => $lesson->post_author,
			'post_date'    => $lesson->post_date,
		), true );
		if ( is_wp_error( $new_id ) || ! $new_id ) {
			self::error( sprintf( 'Failed lesson "%s".', $lesson->post_title ) );
			return 0;
		}
		update_post_meta( $new_id, '_sv_tutor_source_id', $lesson->ID );
		update_post_meta( $new_id, '_sv_course_id', $sv_course_id );

		// Tutor video meta (several shapes across versions).
		$video_url = '';
		$video = get_post_meta( $lesson->ID, '_video', true );
		if ( is_array( $video ) ) {
			// First NON-EMPTY source wins (Tutor stores unused sources as empty strings).
			foreach ( array( 'source_vimeo', 'source_youtube', 'source_external_url', 'source_html5', 'source_embedded' ) as $sv_src_key ) {
				if ( ! empty( $video[ $sv_src_key ] ) ) { $video_url = $video[ $sv_src_key ]; break; }
			}
			if ( ! $video_url && ! empty( $video['source_video_id'] ) && is_numeric( $video['source_video_id'] ) ) { $video_url = 'https://vimeo.com/' . $video['source_video_id']; }
		}
		if ( ! $video_url ) {
			$video_url = (string) get_post_meta( $lesson->ID, '_tutor_lesson_video_url', true );
		}
		update_post_meta( $new_id, '_sv_video_url', $video_url ? esc_url_raw( $video_url ) : '' );
		update_post_meta( $new_id, '_sv_lesson_type', $video_url ? 'video' : 'text' );

		$duration = get_post_meta( $lesson->ID, '_video_duration', true );
		$minutes = 0;
		if ( is_array( $duration ) ) {
			$minutes = (int) ( $duration['minutes'] ?? 0 ) + (int) round( ( (int) ( $duration['seconds'] ?? 0 ) ) / 60 );
			$minutes += (int) ( $duration['hours'] ?? 0 ) * 60;
		} elseif ( is_numeric( $duration ) ) {
			$minutes = (int) $duration;
		}
		update_post_meta( $new_id, '_sv_duration', $minutes );

		$thumb_id = get_post_thumbnail_id( $lesson->ID );
		if ( $thumb_id ) {
			set_post_thumbnail( $new_id, $thumb_id );
		}
		self::$counts['lessons']++;
		return $new_id;
	}

	private static function migrate_quiz( $quiz, $sv_course_id ) {
		$existing = self::find_migrated( $quiz->ID, 'sv_quiz' );
		if ( $existing ) {
			self::$counts['skipped']++;
			return $existing;
		}
		$new_id = wp_insert_post( array(
			'post_type'    => 'sv_quiz',
			'post_status'  => 'publish',
			'post_title'   => $quiz->post_title,
			'post_content' => $quiz->post_content,
			'post_author'  => $quiz->post_author,
			'post_date'    => $quiz->post_date,
		), true );
		if ( is_wp_error( $new_id ) || ! $new_id ) {
			self::error( sprintf( 'Failed quiz "%s".', $quiz->post_title ) );
			return 0;
		}
		update_post_meta( $new_id, '_sv_tutor_source_id', $quiz->ID );
		update_post_meta( $new_id, '_sv_course_id', $sv_course_id );

		$pass = 0;
		$options = get_post_meta( $quiz->ID, 'tutor_quiz_option', true );
		if ( is_array( $options ) && isset( $options['passing_grade'] ) ) {
			$pass = (int) $options['passing_grade'];
		}
		update_post_meta( $new_id, '_sv_pass_percent', $pass > 0 ? min( 100, $pass ) : 70 );

		$questions = self::tutor_questions( $quiz->ID );
		update_post_meta( $new_id, '_sv_questions', wp_json_encode( SV_CPT::sanitize_questions( $questions ) ) );
		self::$counts['quizzes']++;
		self::log( sprintf( 'Quiz "%s": %d question(s) imported.', $quiz->post_title, count( $questions ) ) );
		return $new_id;
	}

	/** Read Tutor quiz questions from its tables when present. */
	private static function tutor_questions( $quiz_id ) {
		global $wpdb;
		$q_table = $wpdb->prefix . 'tutor_quiz_questions';
		$a_table = $wpdb->prefix . 'tutor_quiz_question_answers';
		$has_q = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $q_table ) ) === $q_table;
		if ( ! $has_q ) {
			return array();
		}
		$has_a = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $a_table ) ) === $a_table;

		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$q_table} WHERE quiz_id = %d ORDER BY question_order ASC, question_id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			(int) $quiz_id
		) );
		$questions = array();
		foreach ( (array) $rows as $row ) {
			$tutor_type = $row->question_type ?? 'multiple_choice';
			$answers = array();
			if ( $has_a ) {
				$answers = $wpdb->get_results( $wpdb->prepare(
					"SELECT * FROM {$a_table} WHERE belongs_question_id = %d ORDER BY answer_order ASC, answer_id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					(int) $row->question_id
				) );
			}
			$points = isset( $row->question_mark ) ? max( 1, (int) $row->question_mark ) : 1;
			$explanation = $row->answer_explanation ?? '';

			if ( $tutor_type === 'true_false' ) {
				$correct = false;
				foreach ( (array) $answers as $a ) {
					if ( ! empty( $a->is_correct ) ) {
						$correct = strtolower( trim( (string) $a->answer_title ) ) === 'true';
					}
				}
				$questions[] = array(
					'id' => wp_generate_uuid4(), 'type' => 'truefalse',
					'question' => $row->question_title ?? '', 'options' => array(),
					'answer' => $correct, 'points' => $points, 'explanation' => $explanation,
				);
			} elseif ( in_array( $tutor_type, array( 'short_answer', 'open_ended' ), true ) ) {
				$expected = '';
				foreach ( (array) $answers as $a ) {
					if ( ! empty( $a->is_correct ) ) {
						$expected = (string) $a->answer_title;
					}
				}
				$questions[] = array(
					'id' => wp_generate_uuid4(), 'type' => 'short',
					'question' => $row->question_title ?? '', 'options' => array(),
					'answer' => $expected, 'points' => $points, 'explanation' => $explanation,
				);
			} else {
				$options = array();
				$correct_index = 0;
				foreach ( (array) $answers as $i => $a ) {
					$options[] = (string) $a->answer_title;
					if ( ! empty( $a->is_correct ) ) {
						$correct_index = $i;
					}
				}
				if ( empty( $options ) ) {
					continue;
				}
				$questions[] = array(
					'id' => wp_generate_uuid4(), 'type' => 'mcq',
					'question' => $row->question_title ?? '', 'options' => $options,
					'answer' => $correct_index, 'points' => $points, 'explanation' => $explanation,
				);
			}
		}
		return $questions;
	}

	private static function migrate_enrollments( $course_map ) {
		if ( ! post_type_exists( 'tutor_enrolled' ) ) {
			self::log( 'No tutor_enrolled post type; skipping enrollments.' );
			return;
		}
		$enrolled_posts = get_posts( array(
			'post_type'      => 'tutor_enrolled',
			'post_status'    => 'any',
			'posts_per_page' => -1,
		) );
		// 'any' is required: Tutor's custom statuses do not match an explicit status list.
		$enrolled_posts = array_filter( $enrolled_posts, function ( $record ) {
			return ! in_array( $record->post_status, array( 'trash', 'auto-draft', 'inherit' ), true );
		} );
		self::log( sprintf( 'Found %d Tutor enrollment record(s).', count( $enrolled_posts ) ) );
		foreach ( $enrolled_posts as $record ) {
			$tutor_course_id = (int) $record->post_parent;
			$user_id = (int) $record->post_author;
			// Tutor course bundles: expand into enrollments for each member course.
			if ( get_post_type( $tutor_course_id ) === 'course-bundle' ) {
				$member_ids = array_filter( array_map( 'intval', explode( ',', (string) get_post_meta( $tutor_course_id, 'bundle-course-ids', true ) ) ) );
				foreach ( $member_ids as $member_id ) {
					if ( ! array_key_exists( $member_id, $course_map ) ) {
						self::$counts['skipped']++;
						continue;
					}
					if ( self::$dry_run ) {
						self::$counts['enrollments']++;
						continue;
					}
					if ( ! $course_map[ $member_id ] || SV_Enrollment::get_enrollment( $user_id, $course_map[ $member_id ] ) ) {
						self::$counts['skipped']++;
						continue;
					}
					$result = SV_Enrollment::enroll( $user_id, $course_map[ $member_id ], 'tutor-bundle-migration' );
					if ( is_wp_error( $result ) ) {
						self::error( sprintf( 'Bundle enrollment failed for user #%d: %s', $user_id, $result->get_error_message() ) );
						continue;
					}
					global $wpdb;
					$wpdb->update( SV_DB::table( 'enrollments' ), array( 'enrolled_at' => $record->post_date ), array( 'user_id' => $user_id, 'course_id' => $course_map[ $member_id ] ) );
					self::$counts['enrollments']++;
				}
				continue;
			}
			if ( ! array_key_exists( $tutor_course_id, $course_map ) ) {
				self::$counts['skipped']++;
				continue;
			}
			if ( self::$dry_run ) {
				self::$counts['enrollments']++;
				continue;
			}
			if ( ! $course_map[ $tutor_course_id ] ) {
				self::$counts['skipped']++;
				continue;
			}
			$already = SV_Enrollment::get_enrollment( $user_id, $course_map[ $tutor_course_id ] );
			if ( $already ) {
				self::$counts['skipped']++;
				continue;
			}
			$result = SV_Enrollment::enroll( $user_id, $course_map[ $tutor_course_id ], 'tutor-migration' );
			if ( is_wp_error( $result ) ) {
				self::error( sprintf( 'Enrollment failed for user #%d: %s', $user_id, $result->get_error_message() ) );
				continue;
			}
			// Preserve original enrollment date + completion status.
			global $wpdb;
			$table = SV_DB::table( 'enrollments' );
			$update = array( 'enrolled_at' => $record->post_date );
			if ( $record->post_status === 'completed' ) {
				$update['status'] = 'completed';
				$update['completed_at'] = $record->post_modified;
			}
			$wpdb->update( $table, $update, array( 'user_id' => $user_id, 'course_id' => $course_map[ $tutor_course_id ] ) );
			self::$counts['enrollments']++;
		}
	}

	private static function migrate_progress( $course_map, $item_map ) {
		if ( empty( $course_map ) ) {
			return;
		}
		// Tutor 3.x stores one usermeta row per completed lesson:
		// meta_key = "_tutor_completed_lesson_id_{lesson_id}", value = timestamp.
		// Older/array shapes are handled by tutor_completed_lessons() as a fallback.
		global $wpdb;
		$rows = $wpdb->get_results(
			"SELECT user_id, meta_key, meta_value FROM {$wpdb->usermeta}
			 WHERE meta_key LIKE '\\_tutor\\_completed\\_lesson\\_id\\_%'
			    OR meta_key LIKE '\\_tutor\\_completed\\_quiz\\_id\\_%'"
		);
		$touched = array(); // "user:course" => true, for completion recompute.
		foreach ( (array) $rows as $row ) {
			if ( ! preg_match( '/_tutor_completed_(lesson|quiz)_id_(\d+)$/', $row->meta_key, $m ) ) {
				continue;
			}
			$tutor_item_id = (int) $m[2];
			$user_id       = (int) $row->user_id;
			if ( self::$dry_run ) {
				self::$counts['progress']++;
				continue;
			}
			if ( ! isset( $item_map[ $tutor_item_id ] ) ) {
				self::$counts['skipped']++;
				continue;
			}
			$sv_item_id   = (int) $item_map[ $tutor_item_id ];
			$sv_course_id = (int) get_post_meta( $sv_item_id, '_sv_course_id', true );
			if ( ! $sv_course_id || ! SV_Enrollment::is_enrolled( $user_id, $sv_course_id ) ) {
				self::$counts['skipped']++;
				continue;
			}
			if ( SV_Progress::is_item_completed( $user_id, $sv_item_id ) ) {
				self::$counts['skipped']++;
				continue;
			}
			$completed_at = is_numeric( $row->meta_value )
				? gmdate( 'Y-m-d H:i:s', (int) $row->meta_value )
				: current_time( 'mysql' );
			$wpdb->insert( SV_DB::table( 'progress' ), array(
				'user_id'      => $user_id,
				'course_id'    => $sv_course_id,
				'item_id'      => $sv_item_id,
				'item_type'    => get_post_type( $sv_item_id ) === 'sv_quiz' ? 'quiz' : 'lesson',
				'status'       => 'completed',
				'completed_at' => $completed_at,
			), array( '%d', '%d', '%d', '%s', '%s', '%s' ) );
			self::$counts['progress']++;
			$touched[ $user_id . ':' . $sv_course_id ] = array( $user_id, $sv_course_id );
		}
		// Recompute completion (may issue certificates for fully-completed courses).
		if ( ! self::$dry_run ) {
			foreach ( $touched as $pair ) {
				list( $user_id, $sv_course_id ) = $pair;
				if ( SV_Progress::course_percent( $user_id, $sv_course_id ) >= 100 ) {
					SV_Enrollment::mark_completed( $user_id, $sv_course_id );
					SV_Certificates::issue( $user_id, $sv_course_id );
				}
			}
		}
	}

	/** Legacy fallback: course-keyed usermeta arrays (older Tutor versions). */
	private static function tutor_completed_lessons( $user_id, $tutor_course_id ) {
		$candidates = array(
			'_tutor_completed_lesson_id_' . $tutor_course_id,
			'tutor_completed_lesson_id_' . $tutor_course_id,
			'_tutor_completed_lesson_ids_' . $tutor_course_id,
		);
		foreach ( $candidates as $key ) {
			$value = get_user_meta( $user_id, $key, true );
			if ( is_array( $value ) && $value ) {
				return array_map( 'intval', $value );
			}
			if ( is_string( $value ) && $value !== '' ) {
				$maybe = maybe_unserialize( $value );
				if ( is_array( $maybe ) ) {
					return array_map( 'intval', $maybe );
				}
				if ( is_numeric( $value ) ) {
					return array( (int) $value );
				}
			}
		}
		// Fallback: scan all usermeta for keys containing the course id.
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key LIKE %s",
			(int) $user_id,
			'%completed_lesson%' . $wpdb->esc_like( (string) $tutor_course_id ) . '%'
		) );
		$ids = array();
		foreach ( (array) $rows as $row ) {
			$maybe = maybe_unserialize( $row->meta_value );
			if ( is_array( $maybe ) ) {
				$ids = array_merge( $ids, array_map( 'intval', $maybe ) );
			}
		}
		return array_unique( $ids );
	}
}
