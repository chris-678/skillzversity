<?php
/**
 * Phase 2B — Tutor history migration (attempts, Q&A/lesson discussion,
 * announcements, reviews, assignments).
 *
 * Source, in order:
 *  1. Local Tutor tables (swap-day run on live, Tutor still present).
 *  2. JSON export at uploads/sv-p2-history/export.json (staging runs
 *     against a read-only live export).
 *
 * Idempotent: re-runs skip already-migrated records (option maps +
 * _sv_tutor_source_id meta). Run via wp-admin (Skillzversity LMS →
 * History Migration) or: wp eval 'print_r( SV_P2_Migrate_History::run() );'
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_P2_Migrate_History {

	private static $log = array();
	private static $counts = array();
	private static $dry = false;

	public static function register() {
		add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ), 30 );
		add_action( 'admin_post_sv_p2_run_history_migration', array( __CLASS__, 'handle_run' ) );
	}

	// ---------------------------------------------------------------------
	// Source loading
	// ---------------------------------------------------------------------

	public static function source_mode() {
		global $wpdb;
		$table = $wpdb->prefix . 'tutor_quiz_attempts';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table ) {
			return 'local';
		}
		$uploads = wp_upload_dir();
		if ( file_exists( $uploads['basedir'] . '/sv-p2-history/export.json' ) ) {
			return 'json';
		}
		return 'none';
	}

	private static function load_source() {
		$mode = self::source_mode();
		if ( 'local' === $mode ) {
			global $wpdb;
			$p = $wpdb->prefix;
			$data = array(
				'attempts' => $wpdb->get_results( "SELECT * FROM {$p}tutor_quiz_attempts ORDER BY attempt_id", ARRAY_A ),
				'attempt_answers' => $wpdb->get_results( "SELECT * FROM {$p}tutor_quiz_attempt_answers ORDER BY attempt_answer_id", ARRAY_A ),
				'questions' => $wpdb->get_results( "SELECT question_id, quiz_id, question_type, question_title, question_mark, question_order FROM {$p}tutor_quiz_questions ORDER BY quiz_id, question_order, question_id", ARRAY_A ),
				'question_answers' => $wpdb->get_results( "SELECT answer_id, belongs_question_id, answer_title, is_correct, answer_order FROM {$p}tutor_quiz_question_answers ORDER BY belongs_question_id, answer_order, answer_id", ARRAY_A ),
				'lesson_comments' => $wpdb->get_results( "SELECT c.comment_ID, c.comment_post_ID, c.user_id, c.comment_parent, c.comment_content, c.comment_date, c.comment_approved, c.comment_author FROM {$wpdb->comments} c JOIN {$wpdb->posts} pp ON pp.ID = c.comment_post_ID WHERE pp.post_type = 'lesson' AND c.comment_type = 'comment' ORDER BY c.comment_ID", ARRAY_A ),
				'reviews' => $wpdb->get_results( "SELECT c.comment_ID, c.comment_post_ID, c.user_id, c.comment_content, c.comment_date, c.comment_approved, cm.meta_value AS rating FROM {$wpdb->comments} c LEFT JOIN {$wpdb->commentmeta} cm ON cm.comment_id = c.comment_ID AND cm.meta_key = 'tutor_rating' WHERE c.comment_type = 'tutor_course_rating' ORDER BY c.comment_ID", ARRAY_A ),
				'announcements' => $wpdb->get_results( "SELECT ID, post_title, post_content, post_author, post_parent, post_date, post_status FROM {$wpdb->posts} WHERE post_type = 'tutor_announcements' ORDER BY ID", ARRAY_A ),
				'assignments' => array(),
				'assignment_submits' => $wpdb->get_results( "SELECT comment_ID, comment_post_ID, user_id, comment_content, comment_date, comment_approved FROM {$wpdb->comments} WHERE comment_type = 'tutor_assignment' ORDER BY comment_ID", ARRAY_A ),
			);
			$posts = $wpdb->get_results( "SELECT a.ID, a.post_title, a.post_content, a.post_author, a.post_parent AS topic_id, a.post_date, a.post_status, t.post_title AS topic_title, t.post_parent AS course_id FROM {$wpdb->posts} a LEFT JOIN {$wpdb->posts} t ON t.ID = a.post_parent WHERE a.post_type = 'tutor_assignments' ORDER BY a.ID", ARRAY_A );
			foreach ( $posts as $row ) {
				$row['assignment_option'] = get_post_meta( (int) $row['ID'], 'assignment_option', true );
				$data['assignments'][] = $row;
			}
			foreach ( $data['assignment_submits'] as $i => $row ) {
				$meta = array();
				foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$wpdb->commentmeta} WHERE comment_id = %d", (int) $row['comment_ID'] ), ARRAY_A ) as $m ) {
					$meta[ $m['meta_key'] ] = $m['meta_value'];
				}
				$data['assignment_submits'][ $i ]['meta'] = $meta;
			}
			return $data;
		}
		if ( 'json' === $mode ) {
			$uploads = wp_upload_dir();
			$json = file_get_contents( $uploads['basedir'] . '/sv-p2-history/export.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$data = json_decode( $json, true );
			return is_array( $data ) ? $data : array();
		}
		return array();
	}

	public static function inventory() {
		$data = self::load_source();
		$counts = array();
		foreach ( array( 'attempts', 'attempt_answers', 'questions', 'lesson_comments', 'reviews', 'announcements', 'assignments', 'assignment_submits' ) as $key ) {
			$counts[ $key ] = isset( $data[ $key ] ) ? count( $data[ $key ] ) : 0;
		}
		return $counts;
	}

	// ---------------------------------------------------------------------
	// Run
	// ---------------------------------------------------------------------

	public static function run( $dry_run = false ) {
		self::$dry = (bool) $dry_run;
		self::$log = array();
		self::$counts = array(
			'attempts' => 0, 'attempts_skipped' => 0,
			'qa' => 0, 'qa_skipped' => 0,
			'announcements' => 0, 'announcements_skipped' => 0,
			'reviews' => 0, 'reviews_skipped' => 0,
			'assignments' => 0, 'assignments_skipped' => 0,
			'submissions' => 0, 'submissions_skipped' => 0,
		);
		$data = self::load_source();
		if ( empty( $data ) ) {
			self::log( 'No Tutor history source found (no local Tutor tables, no uploads/sv-p2-history/export.json).' );
			return array( 'counts' => self::$counts, 'log' => self::$log );
		}
		self::log( 'Source mode: ' . self::source_mode() . ( self::$dry ? ' (dry run)' : '' ) );
		self::migrate_attempts( $data );
		self::migrate_qa( $data );
		self::migrate_announcements( $data );
		self::migrate_reviews( $data );
		self::migrate_assignments( $data );
		self::log( 'Done.' );
		return array( 'counts' => self::$counts, 'log' => self::$log );
	}

	private static function log( $msg ) {
		self::$log[] = $msg;
	}

	private static function map_get( $option ) {
		$map = get_option( $option, array() );
		return is_array( $map ) ? $map : array();
	}

	private static function map_set( $option, $map ) {
		if ( ! self::$dry ) {
			update_option( $option, $map, false );
		}
	}

	private static function sv_post_for_tutor( $tutor_id, $post_type ) {
		global $wpdb;
		$id = $wpdb->get_var( $wpdb->prepare(
			"SELECT pm.post_id FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = '_sv_tutor_source_id' AND pm.meta_value = %d AND p.post_type = %s LIMIT 1",
			(int) $tutor_id, $post_type
		) );
		return $id ? (int) $id : 0;
	}

	// ---------------------------------------------------------------------
	// Quiz attempts
	// ---------------------------------------------------------------------

	private static function migrate_attempts( $data ) {
		global $wpdb;
		$map = self::map_get( 'sv_p2_hist_map_attempts' );
		$table = SV_DB::table( 'quiz_attempts' );

		// Index source questions/answers.
		$answers_by_attempt = array();
		foreach ( (array) ( $data['attempt_answers'] ?? array() ) as $row ) {
			$answers_by_attempt[ (int) $row['quiz_attempt_id'] ][ (int) $row['question_id'] ] = $row;
		}
		$qanswers_by_question = array();
		foreach ( (array) ( $data['question_answers'] ?? array() ) as $row ) {
			$qanswers_by_question[ (int) $row['belongs_question_id'] ][] = $row;
		}
		$questions_by_quiz = array();
		foreach ( (array) ( $data['questions'] ?? array() ) as $row ) {
			$questions_by_quiz[ (int) $row['quiz_id'] ][] = $row;
		}

		foreach ( (array) ( $data['attempts'] ?? array() ) as $attempt ) {
			$tutor_attempt_id = (int) $attempt['attempt_id'];
			if ( isset( $map[ $tutor_attempt_id ] ) ) {
				self::$counts['attempts_skipped']++;
				continue;
			}
			$sv_quiz = self::sv_post_for_tutor( (int) $attempt['quiz_id'], 'sv_quiz' );
			$sv_course = self::sv_post_for_tutor( (int) $attempt['course_id'], 'sv_course' );
			if ( ! $sv_quiz ) {
				self::log( "Attempt #$tutor_attempt_id skipped: quiz {$attempt['quiz_id']} not migrated." );
				self::$counts['attempts_skipped']++;
				continue;
			}
			if ( ! $sv_course ) {
				$sv_course = SV_CPT::item_course_id( $sv_quiz );
			}

			// Map Tutor questions -> SV questions (Phase 1 order replication).
			$sv_questions = SV_CPT::get_questions( $sv_quiz );
			$qmap = array(); // tutor question_id => SV question array
			$sv_index = 0;
			foreach ( (array) ( $questions_by_quiz[ (int) $attempt['quiz_id'] ] ?? array() ) as $tq ) {
				$type = $tq['question_type'] ?? 'multiple_choice';
				$tq_answers = $qanswers_by_question[ (int) $tq['question_id'] ] ?? array();
				$included = true;
				if ( ! in_array( $type, array( 'true_false', 'short_answer', 'open_ended' ), true ) && empty( $tq_answers ) ) {
					$included = false; // Phase 1 skipped mcq questions with no options.
				}
				if ( $included && isset( $sv_questions[ $sv_index ] ) ) {
					$qmap[ (int) $tq['question_id'] ] = $sv_questions[ $sv_index ];
					$sv_index++;
				}
			}

			$results = array();
			$pending = false;
			foreach ( $sv_questions as $svq ) {
				// Find the Tutor answer row for this SV question.
				$tutor_qid = null;
				foreach ( $qmap as $tqid => $mapped ) {
					if ( $mapped['id'] === $svq['id'] ) {
						$tutor_qid = $tqid;
						break;
					}
				}
				$row = $tutor_qid !== null ? ( $answers_by_attempt[ $tutor_attempt_id ][ $tutor_qid ] ?? null ) : null;
				$result = array(
					'id' => $svq['id'],
					'type' => $svq['type'],
					'given' => null,
					'correct' => false,
					'points' => max( 1, (int) $svq['points'] ),
					'earned' => 0,
					'explanation' => $svq['explanation'] ?? '',
					'feedback' => '',
				);
				if ( $row ) {
					$result['earned'] = (float) $row['achieved_mark'];
					if ( $svq['type'] === 'mcq' ) {
						$given_ids = maybe_unserialize( (string) $row['given_answer'] );
						$given_ids = is_array( $given_ids ) ? array_map( 'intval', $given_ids ) : array( (int) $row['given_answer'] );
						$tq_answers = $qanswers_by_question[ $tutor_qid ] ?? array();
						$given_index = '';
						foreach ( $tq_answers as $i => $a ) {
							if ( in_array( (int) $a['answer_id'], $given_ids, true ) ) {
								$given_index = $i;
								break;
							}
						}
						$result['given'] = $given_index;
						$result['correct'] = $row['is_correct'] !== null && (int) $row['is_correct'] === 1;
						$result['correct_answer'] = (int) $svq['answer'];
					} elseif ( $svq['type'] === 'truefalse' ) {
						$given_bool = false;
						foreach ( ( $qanswers_by_question[ $tutor_qid ] ?? array() ) as $a ) {
							if ( (int) $a['answer_id'] === (int) $row['given_answer'] ) {
								$given_bool = strtolower( trim( (string) $a['answer_title'] ) ) === 'true';
							}
						}
						$result['given'] = $given_bool;
						$result['correct'] = $row['is_correct'] !== null && (int) $row['is_correct'] === 1;
						$result['correct_answer'] = (bool) $svq['answer'];
					} else {
						$result['given'] = sanitize_textarea_field( (string) $row['given_answer'] );
						if ( $row['is_correct'] === null ) {
							$pending = true;
							$result['pending'] = true;
							$result['feedback'] = __( 'Awaiting review.', 'skillzversity-lms' );
						} else {
							$result['correct'] = (int) $row['is_correct'] === 1;
						}
					}
				}
				$results[] = $result;
			}

			$total_marks = (float) ( $attempt['total_marks'] ?? 0 );
			$earned_marks = (float) ( $attempt['earned_marks'] ?? 0 );
			$score = $total_marks > 0 ? round( ( $earned_marks / $total_marks ) * 100, 2 ) : 0;
			$status = ( ( $attempt['attempt_status'] ?? '' ) === 'review_required' || $pending ) ? 'pending_review' : 'graded';
			$passed = ( ( $attempt['result'] ?? '' ) === 'pass' ) || ( $status === 'graded' && $score >= SV_Quiz::pass_percent( $sv_quiz ) );
			$created = $attempt['attempt_started_at'] ?? current_time( 'mysql' );
			$user_id = (int) $attempt['user_id'];

			if ( self::$dry ) {
				self::log( "Would migrate attempt #$tutor_attempt_id (user $user_id, quiz $sv_quiz, score $score%, $status)." );
				self::$counts['attempts']++;
				continue;
			}
			// DB-level dedupe (another workstream may have inserted a
			// summary-only row for the same Tutor attempt): upgrade it in
			// place to the full per-question format instead of duplicating.
			$existing_id = $wpdb->get_var( $wpdb->prepare(
				"SELECT id FROM {$table} WHERE user_id = %d AND quiz_id = %d AND created_at = %s LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$user_id, $sv_quiz, $created
			) );
			if ( $existing_id ) {
				$wpdb->update( $table, array(
					'course_id' => (int) $sv_course,
					'score_percent' => $score,
					'passed' => $passed ? 1 : 0,
					'status' => $status,
					'answers' => wp_json_encode( $results ),
				), array( 'id' => (int) $existing_id ), array( '%d', '%f', '%d', '%s', '%s' ), array( '%d' ) );
				$map[ $tutor_attempt_id ] = (int) $existing_id;
				self::log( "Attempt #$tutor_attempt_id upgraded in place (existing row $existing_id)." );
				self::$counts['attempts']++;
				continue;
			}
			$wpdb->insert( $table, array(
				'user_id' => $user_id,
				'quiz_id' => $sv_quiz,
				'course_id' => (int) $sv_course,
				'score_percent' => $score,
				'passed' => $passed ? 1 : 0,
				'status' => $status,
				'answers' => wp_json_encode( $results ),
				'created_at' => $created,
			), array( '%d', '%d', '%d', '%f', '%d', '%s', '%s', '%s' ) );
			$map[ $tutor_attempt_id ] = (int) $wpdb->insert_id;
			if ( $passed && get_userdata( $user_id ) ) {
				SV_Progress::mark_complete( $user_id, $sv_quiz );
			}
			self::$counts['attempts']++;
		}
		self::map_set( 'sv_p2_hist_map_attempts', $map );
	}

	// ---------------------------------------------------------------------
	// Q&A (Tutor lesson discussion comments -> sv_qa threads)
	// ---------------------------------------------------------------------

	private static function migrate_qa( $data ) {
		global $wpdb;
		$map = self::map_get( 'sv_p2_hist_map_qa' );
		$table = SV_DB::table( 'qa' );
		$qa_parent = array(); // qa id => parent qa id

		foreach ( (array) ( $data['lesson_comments'] ?? array() ) as $comment ) {
			$cid = (int) $comment['comment_ID'];
			if ( isset( $map[ $cid ] ) ) {
				self::$counts['qa_skipped']++;
				continue;
			}
			if ( (string) $comment['comment_approved'] !== '1' ) {
				self::$counts['qa_skipped']++;
				continue;
			}
			$sv_lesson = self::sv_post_for_tutor( (int) $comment['comment_post_ID'], 'sv_lesson' );
			if ( ! $sv_lesson ) {
				self::$counts['qa_skipped']++;
				continue;
			}
			$parent_qa = 0;
			$comment_parent = (int) $comment['comment_parent'];
			if ( $comment_parent && isset( $map[ $comment_parent ] ) ) {
				$mapped_parent = (int) $map[ $comment_parent ];
				$parent_qa = ! empty( $qa_parent[ $mapped_parent ] ) ? (int) $qa_parent[ $mapped_parent ] : $mapped_parent;
			}
			$body = sanitize_textarea_field( wp_strip_all_tags( (string) $comment['comment_content'] ) );
			if ( '' === $body ) {
				self::$counts['qa_skipped']++;
				continue;
			}
			if ( self::$dry ) {
				$map[ $cid ] = -1;
				self::$counts['qa']++;
				continue;
			}
			$wpdb->insert( $table, array(
				'lesson_id' => $sv_lesson,
				'course_id' => SV_CPT::item_course_id( $sv_lesson ),
				'user_id' => (int) $comment['user_id'],
				'parent_id' => $parent_qa,
				'body' => $body,
				'resolved' => 0,
				'created_at' => $comment['comment_date'],
			), array( '%d', '%d', '%d', '%d', '%s', '%d', '%s' ) );
			$qa_id = (int) $wpdb->insert_id;
			$map[ $cid ] = $qa_id;
			$qa_parent[ $qa_id ] = $parent_qa;
			self::$counts['qa']++;
		}
		self::map_set( 'sv_p2_hist_map_qa', $map );
	}

	// ---------------------------------------------------------------------
	// Announcements
	// ---------------------------------------------------------------------

	private static function migrate_announcements( $data ) {
		global $wpdb;
		$map = self::map_get( 'sv_p2_hist_map_announcements' );
		$table = SV_DB::table( 'announcements' );
		foreach ( (array) ( $data['announcements'] ?? array() ) as $post ) {
			$pid = (int) $post['ID'];
			if ( isset( $map[ $pid ] ) ) {
				self::$counts['announcements_skipped']++;
				continue;
			}
			$sv_course = self::sv_post_for_tutor( (int) $post['post_parent'], 'sv_course' );
			if ( ! $sv_course ) {
				self::log( "Announcement #$pid skipped: course {$post['post_parent']} not migrated." );
				self::$counts['announcements_skipped']++;
				continue;
			}
			if ( self::$dry ) {
				self::log( "Would migrate announcement #$pid to course $sv_course." );
				self::$counts['announcements']++;
				continue;
			}
			$wpdb->insert( $table, array(
				'course_id' => $sv_course,
				'author_id' => (int) $post['post_author'],
				'title' => sanitize_text_field( (string) $post['post_title'] ),
				'body' => wp_kses_post( (string) $post['post_content'] ),
				'pinned' => 0,
				'email_students' => 0,
				'email_offset' => 0,
				'created_at' => $post['post_date'],
			), array( '%d', '%d', '%s', '%s', '%d', '%d', '%d', '%s' ) );
			$map[ $pid ] = (int) $wpdb->insert_id;
			self::$counts['announcements']++;
		}
		self::map_set( 'sv_p2_hist_map_announcements', $map );
	}

	// ---------------------------------------------------------------------
	// Reviews
	// ---------------------------------------------------------------------

	private static function migrate_reviews( $data ) {
		global $wpdb;
		$table = SV_DB::table( 'reviews' );
		$touched_courses = array();
		foreach ( (array) ( $data['reviews'] ?? array() ) as $review ) {
			if ( in_array( (string) $review['comment_approved'], array( 'spam', 'trash' ), true ) ) {
				self::$counts['reviews_skipped']++;
				continue;
			}
			$sv_course = self::sv_post_for_tutor( (int) $review['comment_post_ID'], 'sv_course' );
			$rating = (int) round( (float) ( $review['rating'] ?? 0 ) );
			if ( ! $sv_course || $rating < 1 ) {
				self::$counts['reviews_skipped']++;
				continue;
			}
			$rating = min( 5, $rating );
			$status = (string) $review['comment_approved'] === '1' ? 'approved' : 'pending';
			$user_id = (int) $review['user_id'];
			$existing = SV_P2_Reviews::get_review( $user_id, $sv_course );
			if ( $existing ) {
				self::$counts['reviews_skipped']++;
				continue;
			}
			if ( self::$dry ) {
				self::$counts['reviews']++;
				continue;
			}
			$wpdb->insert( $table, array(
				'course_id' => $sv_course,
				'user_id' => $user_id,
				'rating' => $rating,
				'title' => '',
				'body' => sanitize_textarea_field( wp_strip_all_tags( (string) $review['comment_content'] ) ),
				'status' => $status,
				'created_at' => $review['comment_date'],
			), array( '%d', '%d', '%d', '%s', '%s', '%s', '%s' ) );
			$touched_courses[ $sv_course ] = true;
			self::$counts['reviews']++;
		}
		foreach ( array_keys( $touched_courses ) as $course_id ) {
			SV_P2_Reviews::invalidate( $course_id );
		}
	}

	// ---------------------------------------------------------------------
	// Assignments + submissions
	// ---------------------------------------------------------------------

	private static function migrate_assignments( $data ) {
		global $wpdb;
		$sub_table = SV_DB::table( 'assignment_submissions' );
		$lesson_map = array(); // tutor assignment id => sv lesson id

		foreach ( (array) ( $data['assignments'] ?? array() ) as $post ) {
			$pid = (int) $post['ID'];
			$existing = self::sv_post_for_tutor( $pid, 'sv_lesson' );
			if ( $existing ) {
				$lesson_map[ $pid ] = $existing;
				self::$counts['assignments_skipped']++;
				continue;
			}
			$sv_course = self::sv_post_for_tutor( (int) $post['course_id'], 'sv_course' );
			if ( ! $sv_course ) {
				self::log( "Assignment #$pid skipped: course {$post['course_id']} not migrated." );
				self::$counts['assignments_skipped']++;
				continue;
			}
			if ( self::$dry ) {
				self::log( "Would migrate assignment #$pid \"{$post['post_title']}\" to course $sv_course." );
				$lesson_map[ $pid ] = -1; // Placeholder so dry-run submission counts work.
				self::$counts['assignments']++;
				continue;
			}
			$lesson_id = wp_insert_post( array(
				'post_type' => 'sv_lesson',
				'post_status' => 'publish',
				'post_title' => sanitize_text_field( (string) $post['post_title'] ),
				'post_content' => wp_kses_post( (string) $post['post_content'] ),
				'post_author' => (int) $post['post_author'],
				'post_date' => $post['post_date'],
			), true );
			if ( is_wp_error( $lesson_id ) || ! $lesson_id ) {
				self::$counts['assignments_skipped']++;
				continue;
			}
			$option = is_array( $post['assignment_option'] ?? null ) ? $post['assignment_option'] : array();
			$total_mark = (float) ( $option['total_mark'] ?? 0 );
			$pass_mark = (float) ( $option['pass_mark'] ?? 0 );
			$pass_percent = $total_mark > 0 ? max( 1, min( 100, (int) round( ( $pass_mark / $total_mark ) * 100 ) ) ) : 50;
			$max_mb = isset( $option['upload_file_size_limit'] ) ? max( 1, (int) $option['upload_file_size_limit'] ) : 10;

			update_post_meta( $lesson_id, '_sv_tutor_source_id', $pid );
			update_post_meta( $lesson_id, '_sv_course_id', $sv_course );
			update_post_meta( $lesson_id, '_sv_lesson_type', 'assignment' );
			update_post_meta( $lesson_id, '_sv_p2_assign_instructions', wp_kses_post( (string) $post['post_content'] ) );
			update_post_meta( $lesson_id, '_sv_p2_assign_pass', $pass_percent );
			update_post_meta( $lesson_id, '_sv_p2_assign_max_mb', $max_mb );
			update_post_meta( $lesson_id, '_sv_p2_assign_types', 'pdf,doc,docx,txt,zip,png,jpg,jpeg' );
			update_post_meta( $lesson_id, '_sv_p2_assign_allow_text', '1' );
			update_post_meta( $lesson_id, '_sv_p2_assign_allow_file', '1' );

			// Place into curriculum: matching topic by title, else new topic.
			$curriculum = SV_CPT::get_curriculum( $sv_course );
			$topic_title = trim( (string) ( $post['topic_title'] ?? '' ) );
			$placed = false;
			foreach ( $curriculum as $i => $topic ) {
				if ( $topic_title !== '' && strcasecmp( trim( $topic['title'] ), $topic_title ) === 0 ) {
					$curriculum[ $i ]['items'][] = array( 'type' => 'lesson', 'id' => $lesson_id );
					$placed = true;
					break;
				}
			}
			if ( ! $placed ) {
				$curriculum[] = array(
					'id' => wp_generate_uuid4(),
					'title' => $topic_title !== '' ? $topic_title : __( 'Assignments', 'skillzversity-lms' ),
					'items' => array( array( 'type' => 'lesson', 'id' => $lesson_id ) ),
				);
			}
			SV_CPT::save_curriculum( $sv_course, $curriculum );
			$lesson_map[ $pid ] = $lesson_id;
			self::$counts['assignments']++;
		}

		foreach ( (array) ( $data['assignment_submits'] ?? array() ) as $submit ) {
			$assignment_id = (int) $submit['comment_post_ID'];
			$lesson_id = $lesson_map[ $assignment_id ] ?? self::sv_post_for_tutor( $assignment_id, 'sv_lesson' );
			if ( ! $lesson_id ) {
				self::$counts['submissions_skipped']++;
				continue;
			}
			$user_id = (int) $submit['user_id'];
			if ( $lesson_id > 0 && SV_P2_Assignments::get_submission( $user_id, $lesson_id ) ) {
				self::$counts['submissions_skipped']++;
				continue;
			}
			$approved = (string) $submit['comment_approved'];
			$meta = is_array( $submit['meta'] ?? null ) ? $submit['meta'] : array();
			$status = 'submitted';
			$score = null;
			$passed = null;
			if ( $approved === 'evaluated' ) {
				$marks = $meta['marks'] ?? ( $meta['grade'] ?? null );
				if ( $marks !== null && $marks !== '' ) {
					$status = 'graded';
					$score = max( 0, min( 100, (float) $marks ) );
					$passed = $score >= SV_P2_Assignments::config( $lesson_id )['pass_mark'] ? 1 : 0;
				} else {
					self::log( "Submission {$submit['comment_ID']} marked evaluated without marks; migrated as submitted." );
				}
			}
			if ( self::$dry ) {
				self::$counts['submissions']++;
				continue;
			}
			$wpdb->insert( $sub_table, array(
				'lesson_id' => $lesson_id,
				'course_id' => SV_CPT::item_course_id( $lesson_id ),
				'user_id' => $user_id,
				'body' => sanitize_textarea_field( wp_strip_all_tags( (string) $submit['comment_content'] ) ),
				'status' => $status,
				'score' => $score,
				'passed' => $passed,
				'submitted_at' => $submit['comment_date'],
			), array( '%d', '%d', '%d', '%s', '%s', '%f', '%d', '%s' ) );
			self::$counts['submissions']++;
		}
	}

	// ---------------------------------------------------------------------
	// Admin
	// ---------------------------------------------------------------------

	public static function admin_menu() {
		add_submenu_page( 'skillzversity-lms', __( 'History Migration', 'skillzversity-lms' ), __( 'History Migration', 'skillzversity-lms' ), 'sv_run_migration', 'sv-p2-history', array( __CLASS__, 'admin_page' ) );
	}

	public static function admin_page() {
		if ( ! current_user_can( 'sv_run_migration' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		$inventory = self::inventory();
		$result = get_transient( 'sv_p2_history_result_' . get_current_user_id() );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Tutor History Migration (Phase 2B)', 'skillzversity-lms' ); ?></h1>
			<p><?php esc_html_e( 'Imports Tutor quiz attempts, lesson Q&A/discussion, announcements, course reviews and assignments into the new LMS tables. Safe to re-run: migrated records are skipped.', 'skillzversity-lms' ); ?></p>
			<p><?php echo esc_html( sprintf( __( 'Source: %s', 'skillzversity-lms' ), self::source_mode() ) ); ?></p>
			<table class="widefat striped" style="max-width:480px;">
				<tbody>
				<?php foreach ( $inventory as $key => $count ) : ?>
					<tr><td><?php echo esc_html( $key ); ?></td><td><?php echo esc_html( number_format_i18n( $count ) ); ?></td></tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:16px;">
				<?php wp_nonce_field( 'sv_p2_run_history_migration' ); ?>
				<input type="hidden" name="action" value="sv_p2_run_history_migration">
				<label><input type="checkbox" name="dry_run" value="1"> <?php esc_html_e( 'Dry run (report only)', 'skillzversity-lms' ); ?></label>
				<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Run history migration', 'skillzversity-lms' ); ?></button></p>
			</form>
			<?php if ( is_array( $result ) ) : ?>
				<h2><?php esc_html_e( 'Last run', 'skillzversity-lms' ); ?></h2>
				<pre style="background:#fff;border:1px solid #dcdcde;padding:12px;max-height:320px;overflow:auto;"><?php echo esc_html( wp_json_encode( $result['counts'], JSON_PRETTY_PRINT ) . "\n\n" . implode( "\n", $result['log'] ) ); ?></pre>
			<?php endif; ?>
		</div>
		<?php
	}

	public static function handle_run() {
		if ( ! current_user_can( 'sv_run_migration' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		check_admin_referer( 'sv_p2_run_history_migration' );
		$result = self::run( ! empty( $_POST['dry_run'] ) );
		set_transient( 'sv_p2_history_result_' . get_current_user_id(), $result, HOUR_IN_SECONDS );
		SV_P2B_Core::redirect_admin( 'sv-p2-history', array( 'sv_p2_msg' => rawurlencode( __( 'History migration finished.', 'skillzversity-lms' ) ) ) );
	}
}
