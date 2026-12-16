<?php
/**
 * Skillzversity LMS — Tutor-style admin replica: extended quiz engine.
 *
 * Extends the legacy quiz schema (mcq / truefalse / short) with the full
 * Tutor question set: multiple-correct MCQ, image answering, fill in the
 * blanks, matching, ordering and open-ended/essay questions, plus per-quiz
 * Tutor settings (feedback mode, layout, max questions, …).
 *
 * Integration contract with the existing engine (class-sv-quiz.php):
 *  - SV_CPT::sanitize_questions() delegates here, so every stored question
 *    is normalized by sanitize_questions(). Legacy keys (id, type, question,
 *    options[], answer, points, explanation) are always present and
 *    `options` always stays a plain string list, so legacy consumers keep
 *    working. Image options use the parallel `option_images` array instead
 *    of changing the option shape.
 *  - SV_Quiz::submit() delegates grading to grade_question() when
 *    supports() is true, and render_form() delegates rendering to
 *    render_question(). supports() is true for every question that needs
 *    the new renderer/grader, so the legacy path never sees a shape it
 *    cannot handle.
 *  - SV_Quiz::public_questions() strips questions to id/type/question/
 *    options/points before rendering. render_question()/supports() recover
 *    the full stored question by ID (lookup_question()) so extended data
 *    (pairs, blanks, images, flags) is available in the player.
 *  - Answers for multi-value questions travel as JSON strings (the REST
 *    and AJAX submit endpoints sanitize non-scalar answers to ''), and
 *    grade_question() decodes them. Direct SV_Quiz::submit() callers may
 *    pass real arrays.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_Replica_Quiz {

	/** @var array<string,array{quiz_id:int,question:array}> Question ID => lookup cache. */
	private static $lookup_cache = array();

	/** @var array<int,array> Quiz ID => sanitized questions cache. */
	private static $quiz_questions = array();

	/** @var array<int,array> Quiz ID => settings cache. */
	private static $settings_cache = array();

	/** @var bool Player assets already enqueued this request. */
	private static $player_enqueued = false;

	public static function register() {
		add_action( 'wp_ajax_svr_quiz_import', array( __CLASS__, 'ajax_import' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'maybe_enqueue_player' ), 5 );
	}

	/** Question type key => label (Tutor order). */
	public static function types() {
		$t = 'skillzversity-lms';
		return array(
			'truefalse' => __( 'True/False', $t ),
			'mcq'       => __( 'Multiple Choice', $t ),
			'essay'     => __( 'Open Ended/Essay', $t ),
			'fillblank' => __( 'Fill in the Blanks', $t ),
			'short'     => __( 'Short Answer', $t ),
			'matching'  => __( 'Matching', $t ),
			'image'     => __( 'Image Answering', $t ),
			'ordering'  => __( 'Ordering', $t ),
		);
	}

	/** Map legacy/Tutor type spellings onto our type keys. */
	public static function normalize_type( $type ) {
		$type = sanitize_key( (string) $type );
		$map  = array(
			'truefalse'        => 'truefalse',
			'true_false'       => 'truefalse',
			'true-false'       => 'truefalse',
			'mcq'              => 'mcq',
			'multiple_choice'  => 'mcq',
			'multiple-choice'  => 'mcq',
			'single_choice'    => 'mcq',
			'essay'            => 'essay',
			'open_ended'       => 'essay',
			'open-ended'       => 'essay',
			'openended'        => 'essay',
			'fillblank'        => 'fillblank',
			'fill_in_the_blank' => 'fillblank',
			'fill_in_the_blanks' => 'fillblank',
			'fill-in-the-blank' => 'fillblank',
			'short'            => 'short',
			'short_answer'     => 'short',
			'short-answer'     => 'short',
			'matching'         => 'matching',
			'image'            => 'image',
			'image_answering'  => 'image',
			'image-answering'  => 'image',
			'ordering'         => 'ordering',
			'order'            => 'ordering',
		);
		return $map[ $type ] ?? 'mcq';
	}

	// ---------------------------------------------------------------------
	// Schema
	// ---------------------------------------------------------------------

	/**
	 * Normalize questions to the extended schema (backward compatible).
	 *
	 * Every question carries: id, type, question, description, options
	 * (string list), option_images (parallel attachment IDs), answer,
	 * answers (correct indexes for multiple-correct), multiple, accepted
	 * (short-answer alternatives), blanks (fillblank), pairs (matching),
	 * items (ordering), points, explanation, required, randomize,
	 * display_points, char_limit.
	 */
	public static function sanitize_questions( $questions ) {
		$out = array();
		foreach ( (array) $questions as $q ) {
			if ( ! is_array( $q ) ) {
				continue;
			}
			$type = self::normalize_type( $q['type'] ?? 'mcq' );

			// Options: accept plain strings or {text, image_id} objects.
			$options       = array();
			$option_images = array();
			foreach ( (array) ( $q['options'] ?? array() ) as $opt ) {
				if ( is_array( $opt ) ) {
					$options[]       = sanitize_text_field( $opt['text'] ?? ( $opt['title'] ?? '' ) );
					$option_images[] = absint( $opt['image_id'] ?? ( $opt['image'] ?? 0 ) );
				} else {
					$options[]       = sanitize_text_field( (string) $opt );
					$option_images[] = 0;
				}
			}
			foreach ( (array) ( $q['option_images'] ?? array() ) as $i => $img ) {
				if ( isset( $option_images[ $i ] ) ) {
					$option_images[ $i ] = absint( $img );
				}
			}

			// Correct answers (indexes) for mcq / image.
			$answers = array();
			foreach ( (array) ( $q['answers'] ?? array() ) as $a ) {
				$answers[] = absint( $a );
			}
			$answers  = array_values( array_unique( array_filter( $answers, function ( $a ) use ( $options ) {
				return $a < count( $options );
			} ) ) );
			sort( $answers );
			$multiple = ! empty( $q['multiple'] ) || count( $answers ) > 1;

			$question_text = sanitize_textarea_field( $q['question'] ?? '' );
			$answer        = $q['answer'] ?? '';

			$accepted = array();
			foreach ( (array) ( $q['accepted'] ?? array() ) as $acc ) {
				$acc = sanitize_text_field( (string) $acc );
				if ( '' !== $acc ) {
					$accepted[] = $acc;
				}
			}
			$accepted = array_values( array_unique( $accepted ) );

			$blanks = array();
			$pairs  = array();
			$items  = array();

			switch ( $type ) {
				case 'mcq':
				case 'image':
					$answer = absint( $answer );
					if ( $multiple ) {
						if ( ! $answers ) {
							$answers = array( $answer );
						}
					} else {
						$answers = array( $answer );
					}
					break;
				case 'truefalse':
					$answer = ( $answer === true || $answer === 'true' || $answer === 1 || $answer === '1' );
					break;
				case 'short':
				case 'essay':
					$answer = sanitize_textarea_field( (string) $answer );
					break;
				case 'fillblank':
					$answer = '';
					foreach ( (array) ( $q['blanks'] ?? array() ) as $blank ) {
						$list = array();
						foreach ( (array) $blank as $acc ) {
							$acc = sanitize_text_field( (string) $acc );
							if ( '' !== $acc ) {
								$list[] = $acc;
							}
						}
						$blanks[] = array_values( array_unique( $list ) );
					}
					$tokens = substr_count( $question_text, '{blank}' );
					if ( 0 === $tokens && $blanks ) {
						$question_text .= str_repeat( ' {blank}', count( $blanks ) );
						$tokens = count( $blanks );
					}
					while ( count( $blanks ) < $tokens ) {
						$blanks[] = array();
					}
					$blanks = array_slice( $blanks, 0, max( $tokens, 0 ) );
					break;
				case 'matching':
					$answer = '';
					foreach ( (array) ( $q['pairs'] ?? array() ) as $pair ) {
						if ( ! is_array( $pair ) ) {
							continue;
						}
						$left  = sanitize_text_field( $pair['left'] ?? ( $pair[0] ?? '' ) );
						$right = sanitize_text_field( $pair['right'] ?? ( $pair[1] ?? '' ) );
						if ( '' === $left && '' === $right ) {
							continue;
						}
						$pairs[] = array( 'left' => $left, 'right' => $right );
					}
					break;
				case 'ordering':
					$answer = '';
					foreach ( (array) ( $q['items'] ?? array() ) as $item ) {
						$item = sanitize_text_field( is_array( $item ) ? ( $item['text'] ?? '' ) : (string) $item );
						if ( '' !== $item ) {
							$items[] = $item;
						}
					}
					break;
			}

			$out[] = array(
				'id'             => sanitize_key( $q['id'] ?? '' ) ?: wp_generate_uuid4(),
				'type'           => $type,
				'question'       => $question_text,
				'description'    => sanitize_textarea_field( $q['description'] ?? '' ),
				'options'        => $options,
				'option_images'  => $option_images,
				'answer'         => $answer,
				'answers'        => $answers,
				'multiple'       => $multiple ? 1 : 0,
				'accepted'       => $accepted,
				'blanks'         => $blanks,
				'pairs'          => $pairs,
				'items'          => $items,
				'points'         => max( 1, absint( $q['points'] ?? 1 ) ),
				'explanation'    => sanitize_textarea_field( $q['explanation'] ?? '' ),
				'required'       => ! empty( $q['required'] ) ? 1 : 0,
				'randomize'      => ! empty( $q['randomize'] ) ? 1 : 0,
				'display_points' => isset( $q['display_points'] ) ? ( ! empty( $q['display_points'] ) ? 1 : 0 ) : 1,
				'char_limit'     => absint( $q['char_limit'] ?? 0 ),
			);
		}
		return $out;
	}

	/** Recover the full stored question (public_questions strips extras). */
	public static function lookup_question( $question_id ) {
		$question_id = sanitize_key( (string) $question_id );
		if ( '' === $question_id ) {
			return null;
		}
		if ( isset( self::$lookup_cache[ $question_id ] ) ) {
			return self::$lookup_cache[ $question_id ];
		}
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_sv_questions' AND meta_value LIKE %s LIMIT 5", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			'%' . $wpdb->esc_like( $question_id ) . '%'
		) );
		foreach ( (array) $rows as $row ) {
			$quiz_id = (int) $row->post_id;
			if ( ! isset( self::$quiz_questions[ $quiz_id ] ) ) {
				$decoded = json_decode( (string) $row->meta_value, true );
				self::$quiz_questions[ $quiz_id ] = is_array( $decoded ) ? self::sanitize_questions( $decoded ) : array();
			}
			foreach ( self::$quiz_questions[ $quiz_id ] as $q ) {
				self::$lookup_cache[ $q['id'] ] = array( 'quiz_id' => $quiz_id, 'question' => $q );
			}
			if ( isset( self::$lookup_cache[ $question_id ] ) ) {
				return self::$lookup_cache[ $question_id ];
			}
		}
		return null;
	}

	/** Full question for $q (merges the stored copy when $q is stripped). */
	public static function full_question( $q ) {
		if ( ! is_array( $q ) ) {
			return array();
		}
		// Questions from SV_CPT::get_questions() carry every schema key;
		// public_questions() keeps only id/type/question/options/points.
		if ( isset( $q['description'] ) && isset( $q['answers'] ) ) {
			return $q;
		}
		$found = self::lookup_question( $q['id'] ?? '' );
		if ( $found ) {
			return $found['question'];
		}
		$clean = self::sanitize_questions( array( $q ) );
		return $clean[0] ?? $q;
	}

	/** Quiz ID owning a question, or 0 when unknown. */
	public static function quiz_id_for( $q ) {
		$found = self::lookup_question( is_array( $q ) ? ( $q['id'] ?? '' ) : $q );
		return $found ? (int) $found['quiz_id'] : 0;
	}

	/**
	 * Does this question need the extended renderer/grader?
	 * True for new types, multiple-correct, image options, randomize,
	 * required/description/display-points flags, and whenever the quiz
	 * settings need player handling (subset, order, layout, …).
	 */
	public static function supports( $q ) {
		$full = self::full_question( $q );
		if ( ! $full ) {
			return false;
		}
		$type = $full['type'] ?? 'mcq';
		if ( in_array( $type, array( 'fillblank', 'matching', 'image', 'ordering', 'essay', 'short' ), true ) ) {
			return true;
		}
		if ( ! empty( $full['multiple'] ) || ! empty( $full['randomize'] ) || ! empty( $full['required'] ) ) {
			return true;
		}
		if ( '' !== ( $full['description'] ?? '' ) || empty( $full['display_points'] ) ) {
			return true;
		}
		foreach ( (array) ( $full['option_images'] ?? array() ) as $img ) {
			if ( $img ) {
				return true;
			}
		}
		$quiz_id = self::quiz_id_for( $full );
		if ( $quiz_id && self::settings_need_player( self::get_settings( $quiz_id ) ) ) {
			return true;
		}
		return false;
	}

	/** Quiz settings that require the extended player script. */
	public static function settings_need_player( $settings ) {
		return (int) ( $settings['max_questions'] ?? 0 ) > 0
			|| 'random' === ( $settings['order'] ?? '' )
			|| ! empty( $settings['hide_question_number'] )
			|| '' !== ( $settings['layout'] ?? '' )
			|| ! empty( $settings['hide_time'] )
			|| 'retry' === ( $settings['feedback_mode'] ?? '' );
	}

	// ---------------------------------------------------------------------
	// Quiz settings
	// ---------------------------------------------------------------------

	public static function settings_defaults() {
		return array(
			'time_limit_value'   => 0,
			'time_limit_unit'    => 'minutes', // seconds|minutes|hours
			'hide_time'          => 0,
			'feedback_mode'      => 'default', // default|reveal|retry
			'attempts_allowed'   => 0,         // 0 = unlimited (global setting may cap)
			'passing_grade'      => 70,
			'max_questions'      => 0,         // 0 = all questions
			'auto_start'         => 0,
			'layout'             => '',        // '' inherit global | single | stepped
			'order'              => 'sequential', // sequential|random
			'hide_question_number' => 0,
			'short_char_limit'   => 200,
			'essay_char_limit'   => 500,
		);
	}

	public static function get_settings( $quiz_id ) {
		$quiz_id = (int) $quiz_id;
		if ( isset( self::$settings_cache[ $quiz_id ] ) ) {
			return self::$settings_cache[ $quiz_id ];
		}
		$stored = get_post_meta( $quiz_id, '_sv_quiz_settings', true );
		if ( is_string( $stored ) && '' !== $stored ) {
			$decoded = json_decode( $stored, true );
			$stored  = is_array( $decoded ) ? $decoded : array();
		}
		$settings = array_merge( self::settings_defaults(), is_array( $stored ) ? $stored : array() );
		// Legacy quizzes without settings meta: reflect the enforcement meta.
		if ( ! is_array( $stored ) || ! $stored ) {
			$settings['time_limit_value'] = max( 0, (int) get_post_meta( $quiz_id, '_sv_time_limit', true ) );
			$settings['attempts_allowed'] = max( 0, (int) get_post_meta( $quiz_id, '_sv_attempt_limit', true ) );
			$pass = (int) get_post_meta( $quiz_id, '_sv_pass_percent', true );
			$settings['passing_grade'] = $pass > 0 ? min( 100, $pass ) : 70;
		}
		self::$settings_cache[ $quiz_id ] = $settings;
		return $settings;
	}

	/** Sanitize + store quiz settings, syncing the enforcement meta. */
	public static function save_settings( $quiz_id, $data ) {
		$quiz_id = (int) $quiz_id;
		$data    = is_array( $data ) ? $data : array();
		$current = self::get_settings( $quiz_id );

		$unit = sanitize_key( $data['time_limit_unit'] ?? $current['time_limit_unit'] );
		if ( ! in_array( $unit, array( 'seconds', 'minutes', 'hours' ), true ) ) {
			$unit = 'minutes';
		}
		$value = max( 0, (float) ( $data['time_limit_value'] ?? $current['time_limit_value'] ) );
		$minutes = 'seconds' === $unit ? (int) ceil( $value / 60 ) : ( 'hours' === $unit ? (int) round( $value * 60 ) : (int) round( $value ) );

		$feedback = sanitize_key( $data['feedback_mode'] ?? $current['feedback_mode'] );
		if ( ! in_array( $feedback, array( 'default', 'reveal', 'retry' ), true ) ) {
			$feedback = 'default';
		}
		$layout = sanitize_key( $data['layout'] ?? $current['layout'] );
		if ( ! in_array( $layout, array( '', 'single', 'stepped' ), true ) ) {
			$layout = '';
		}
		$order = sanitize_key( $data['order'] ?? $current['order'] );
		if ( ! in_array( $order, array( 'sequential', 'random' ), true ) ) {
			$order = 'sequential';
		}
		$passing = isset( $data['passing_grade'] ) ? max( 1, min( 100, (int) $data['passing_grade'] ) ) : (int) $current['passing_grade'];

		$settings = array(
			'time_limit_value'     => $value,
			'time_limit_unit'      => $unit,
			'hide_time'            => ! empty( $data['hide_time'] ) ? 1 : 0,
			'feedback_mode'        => $feedback,
			'attempts_allowed'     => max( 0, absint( $data['attempts_allowed'] ?? $current['attempts_allowed'] ) ),
			'passing_grade'        => $passing,
			'max_questions'        => max( 0, absint( $data['max_questions'] ?? $current['max_questions'] ) ),
			'auto_start'           => ! empty( $data['auto_start'] ) ? 1 : 0,
			'layout'               => $layout,
			'order'                => $order,
			'hide_question_number' => ! empty( $data['hide_question_number'] ) ? 1 : 0,
			'short_char_limit'     => max( 0, absint( $data['short_char_limit'] ?? $current['short_char_limit'] ) ),
			'essay_char_limit'     => max( 0, absint( $data['essay_char_limit'] ?? $current['essay_char_limit'] ) ),
		);

		update_post_meta( $quiz_id, '_sv_quiz_settings', $settings );
		// Sync the meta the existing Settings enforcement reads.
		update_post_meta( $quiz_id, '_sv_time_limit', $minutes );
		update_post_meta( $quiz_id, '_sv_attempt_limit', $settings['attempts_allowed'] );
		update_post_meta( $quiz_id, '_sv_pass_percent', $settings['passing_grade'] );
		self::$settings_cache[ $quiz_id ] = $settings;
		return $settings;
	}

	/**
	 * Deterministic max-questions subset for a student attempt.
	 * Returns null when every question is presented. The seed includes the
	 * student's attempt count so render-time and grade-time agree, and a
	 * retake draws a fresh subset.
	 */
	public static function subset_ids( $quiz_id, $user_id ) {
		$quiz_id  = (int) $quiz_id;
		$settings = self::get_settings( $quiz_id );
		$max      = (int) $settings['max_questions'];
		if ( $max <= 0 ) {
			return null;
		}
		$questions = class_exists( 'SV_CPT' ) ? SV_CPT::get_questions( $quiz_id ) : array();
		if ( count( $questions ) <= $max ) {
			return null;
		}
		$attempts = class_exists( 'SV_Quiz' ) ? SV_Quiz::attempts_count( (int) $user_id, $quiz_id ) : 0;
		$seed     = $user_id . '|' . $quiz_id . '|' . $attempts;
		$ids      = array_map( function ( $q ) { return $q['id']; }, $questions );
		usort( $ids, function ( $a, $b ) use ( $seed ) {
			return strcmp( md5( $seed . '|' . $a ), md5( $seed . '|' . $b ) );
		} );
		return array_slice( $ids, 0, $max );
	}

	// ---------------------------------------------------------------------
	// Grading
	// ---------------------------------------------------------------------

	/** Lowercase, punctuation-insensitive text normalization for matching. */
	public static function normalize_text( $text ) {
		$text = mb_strtolower( trim( (string) $text ) );
		$text = preg_replace( '/[^\p{L}\p{N}\s]/u', '', $text );
		$text = preg_replace( '/\s+/u', ' ', $text );
		return trim( (string) $text );
	}

	/** Decode a submitted answer (JSON string from the player, or raw). */
	public static function decode_given( $given ) {
		if ( is_string( $given ) ) {
			$trim = trim( $given );
			if ( '' !== $trim && ( '[' === $trim[0] || '{' === $trim[0] ) ) {
				$decoded = json_decode( $trim, true );
				if ( is_array( $decoded ) ) {
					return $decoded;
				}
			}
		}
		return $given;
	}

	/** @return int[] Sanitized index list from a submitted value. */
	private static function index_list( $given ) {
		$given = self::decode_given( $given );
		if ( is_scalar( $given ) && '' !== (string) $given ) {
			$given = array( $given );
		}
		$out = array();
		foreach ( (array) $given as $v ) {
			if ( is_scalar( $v ) && '' !== (string) $v ) {
				$out[] = absint( $v );
			}
		}
		return array_values( array_unique( $out ) );
	}

	private static function text_matches( $given, $accepted ) {
		$norm = self::normalize_text( $given );
		if ( '' === $norm ) {
			return false;
		}
		foreach ( (array) $accepted as $acc ) {
			if ( $norm === self::normalize_text( $acc ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Grade one question.
	 *
	 * @return array Partial attempt row: correct, earned, correct_answer
	 *               (human-readable), feedback, pending, given.
	 */
	public static function grade_question( $q, $given ) {
		$q      = self::full_question( $q );
		$type   = $q['type'] ?? 'mcq';
		$points = max( 1, (int) ( $q['points'] ?? 1 ) );
		$given  = self::decode_given( $given );

		$row = array(
			'correct'        => false,
			'earned'         => 0.0,
			'correct_answer' => '',
			'feedback'       => '',
			'pending'        => false,
			'given'          => $given,
		);

		$empty = ( null === $given || '' === $given || array() === $given );
		if ( $empty ) {
			$row['given'] = is_array( $given ) ? array() : '';
			if ( ! empty( $q['required'] ) ) {
				$row['feedback'] = __( 'This question is required.', 'skillzversity-lms' );
			}
			$row['correct_answer'] = self::correct_answer_text( $q );
			return self::apply_subset( $q, $row, $points );
		}

		switch ( $type ) {
			case 'mcq':
			case 'image':
				$options = (array) ( $q['options'] ?? array() );
				if ( ! empty( $q['multiple'] ) ) {
					$picks   = self::index_list( $given );
					$correct = array_map( 'absint', (array) ( $q['answers'] ?? array() ) );
					$hits    = count( array_intersect( $picks, $correct ) );
					$wrong   = count( array_diff( $picks, $correct ) );
					$ratio   = $correct ? max( 0, ( $hits - $wrong ) / count( $correct ) ) : 0;
					$row['earned']  = round( $points * $ratio, 2 );
					$row['correct'] = ( $hits === count( $correct ) && 0 === $wrong );
					$row['given']   = $picks;
				} else {
					$picks = self::index_list( $given );
					$pick  = $picks[0] ?? -1;
					$row['correct'] = ( $pick === (int) ( $q['answer'] ?? 0 ) );
					$row['earned']  = $row['correct'] ? (float) $points : 0.0;
					$row['given']   = $pick >= 0 ? $pick : '';
				}
				break;

			case 'truefalse':
				$given_bool = ( $given === true || $given === 'true' || $given === 1 || $given === '1' );
				$row['correct'] = ( $given_bool === (bool) ( $q['answer'] ?? false ) );
				$row['earned']  = $row['correct'] ? (float) $points : 0.0;
				$row['given']   = $given_bool ? 'true' : 'false';
				break;

			case 'fillblank':
				$blanks  = (array) ( $q['blanks'] ?? array() );
				$answers = is_array( $given ) ? array_values( $given ) : array( (string) $given );
				$row['given'] = array_map( function ( $v ) { return sanitize_text_field( (string) $v ); }, $answers );
				$hits = 0;
				foreach ( $blanks as $i => $accepted ) {
					if ( isset( $answers[ $i ] ) && self::text_matches( (string) $answers[ $i ], (array) $accepted ) ) {
						$hits++;
					}
				}
				$total = max( 1, count( $blanks ) );
				$row['earned']  = round( $points * ( $hits / $total ), 2 );
				$row['correct'] = ( $hits === count( $blanks ) && count( $blanks ) > 0 );
				break;

			case 'matching':
				$pairs  = (array) ( $q['pairs'] ?? array() );
				$rights = array_map( function ( $p ) { return $p['right']; }, $pairs );
				$picks  = is_array( $given ) ? array_values( $given ) : array( $given );
				$norm   = array();
				foreach ( $picks as $i => $pick ) {
					if ( is_numeric( $pick ) ) {
						$norm[ $i ] = (int) $pick;
					} else {
						$idx = array_search( (string) $pick, $rights, true );
						$norm[ $i ] = false === $idx ? -1 : (int) $idx;
					}
				}
				$row['given'] = $norm;
				$hits = 0;
				foreach ( $pairs as $i => $pair ) {
					if ( isset( $norm[ $i ] ) && $norm[ $i ] === $i ) {
						$hits++;
					}
				}
				$total = max( 1, count( $pairs ) );
				$row['earned']  = round( $points * ( $hits / $total ), 2 );
				$row['correct'] = ( $hits === count( $pairs ) && count( $pairs ) > 0 );
				break;

			case 'ordering':
				$items = (array) ( $q['items'] ?? array() );
				$order = is_array( $given ) ? array_values( $given ) : array( $given );
				$norm  = array();
				foreach ( $order as $pos => $v ) {
					if ( is_numeric( $v ) ) {
						$norm[ $pos ] = (int) $v;
					} else {
						$idx = array_search( (string) $v, $items, true );
						$norm[ $pos ] = false === $idx ? -1 : (int) $idx;
					}
				}
				$row['given'] = $norm;
				$hits = 0;
				foreach ( $items as $i => $item ) {
					if ( isset( $norm[ $i ] ) && $norm[ $i ] === $i ) {
						$hits++;
					}
				}
				$total = max( 1, count( $items ) );
				$row['earned']  = round( $points * ( $hits / $total ), 2 );
				$row['correct'] = ( $hits === count( $items ) && count( $items ) > 0 );
				break;

			case 'short':
				$text = sanitize_textarea_field( is_scalar( $given ) ? (string) $given : '' );
				$row['given'] = $text;
				$accepted = array_merge( array( (string) ( $q['answer'] ?? '' ) ), (array) ( $q['accepted'] ?? array() ) );
				if ( self::text_matches( $text, $accepted ) ) {
					$row['correct'] = true;
					$row['earned']  = (float) $points;
				} else {
					$row = self::ai_grade( $q, $text, $row, $points );
				}
				break;

			case 'essay':
				$text = sanitize_textarea_field( is_scalar( $given ) ? (string) $given : '' );
				$row['given'] = $text;
				$row = self::ai_grade( $q, $text, $row, $points );
				break;
		}

		$row['correct_answer'] = self::correct_answer_text( $q );

		// Feedback mode "reveal" shows the correct answer inline.
		$quiz_id = self::quiz_id_for( $q );
		if ( $quiz_id && ! $row['correct'] && ! $row['pending'] ) {
			$settings = self::get_settings( $quiz_id );
			if ( 'reveal' === $settings['feedback_mode'] && '' !== $row['correct_answer'] ) {
				$reveal = sprintf(
					/* translators: %s: correct answer */
					__( 'Correct answer: %s', 'skillzversity-lms' ),
					$row['correct_answer']
				);
				$row['feedback'] = $row['feedback'] ? $row['feedback'] . "\n" . $reveal : $reveal;
			}
		}

		return self::apply_subset( $q, $row, $points );
	}

	/** AI-grade a free-text answer; WP_Error (no key) becomes pending review. */
	private static function ai_grade( $q, $text, $row, $points ) {
		if ( '' === trim( $text ) ) {
			return $row;
		}
		$expected = (string) ( $q['answer'] ?? '' );
		if ( '' === trim( $expected ) ) {
			$expected = __( 'A complete, thoughtful response that addresses the question.', 'skillzversity-lms' );
		}
		$graded = class_exists( 'SV_AI' ) ? SV_AI::grade_short_answer( $q['question'] ?? '', $expected, $text ) : new WP_Error( 'sv_ai_unavailable' );
		if ( is_wp_error( $graded ) ) {
			$row['pending']  = true;
			$row['feedback'] = __( 'Awaiting review.', 'skillzversity-lms' );
			return $row;
		}
		$row['earned']   = round( $points * ( (float) $graded['score_percent'] / 100 ), 2 );
		$row['correct']  = (float) $graded['score_percent'] >= 50;
		$row['feedback'] = (string) ( $graded['feedback'] ?? '' );
		return $row;
	}

	/**
	 * Max-questions subset accounting.
	 *
	 * SV_Quiz::submit() totals the points of every question, so presented
	 * questions are scaled by total/subset points and excluded questions
	 * earn 0 — the attempt percent then matches the presented subset.
	 */
	private static function apply_subset( $q, $row, $points ) {
		$quiz_id = self::quiz_id_for( $q );
		if ( ! $quiz_id ) {
			return $row;
		}
		$subset = self::subset_ids( $quiz_id, get_current_user_id() );
		if ( null === $subset ) {
			return $row;
		}
		if ( ! in_array( $q['id'], $subset, true ) ) {
			$row['earned']   = 0.0;
			$row['correct']  = false;
			$row['pending']  = false;
			$row['feedback'] = '';
			$row['excluded'] = true;
			return $row;
		}
		$questions = SV_CPT::get_questions( $quiz_id );
		$total_pts = 0;
		$sub_pts   = 0;
		foreach ( $questions as $qq ) {
			$total_pts += max( 1, (int) $qq['points'] );
			if ( in_array( $qq['id'], $subset, true ) ) {
				$sub_pts += max( 1, (int) $qq['points'] );
			}
		}
		if ( $sub_pts > 0 && $total_pts > $sub_pts ) {
			$row['earned'] = round( (float) $row['earned'] * ( $total_pts / $sub_pts ), 2 );
		}
		return $row;
	}

	/** Human-readable correct answer for review screens. */
	public static function correct_answer_text( $q ) {
		$q    = self::full_question( $q );
		$type = $q['type'] ?? 'mcq';
		switch ( $type ) {
			case 'mcq':
			case 'image':
				$options = (array) ( $q['options'] ?? array() );
				if ( ! empty( $q['multiple'] ) ) {
					$texts = array();
					foreach ( (array) ( $q['answers'] ?? array() ) as $i ) {
						if ( isset( $options[ $i ] ) ) {
							$texts[] = $options[ $i ];
						}
					}
					return implode( ', ', $texts );
				}
				return (string) ( $options[ (int) ( $q['answer'] ?? 0 ) ] ?? '' );
			case 'truefalse':
				return ! empty( $q['answer'] ) ? __( 'True', 'skillzversity-lms' ) : __( 'False', 'skillzversity-lms' );
			case 'short':
			case 'essay':
				return (string) ( $q['answer'] ?? '' );
			case 'fillblank':
				$parts = array();
				foreach ( (array) ( $q['blanks'] ?? array() ) as $accepted ) {
					$parts[] = (string) ( $accepted[0] ?? '' );
				}
				return implode( ' | ', $parts );
			case 'matching':
				$parts = array();
				foreach ( (array) ( $q['pairs'] ?? array() ) as $pair ) {
					$parts[] = $pair['left'] . ' → ' . $pair['right'];
				}
				return implode( '; ', $parts );
			case 'ordering':
				return implode( ' → ', (array) ( $q['items'] ?? array() ) );
		}
		return '';
	}

	// ---------------------------------------------------------------------
	// Player rendering
	// ---------------------------------------------------------------------

	/** Enqueue the tiny player script/style only where quizzes can appear. */
	public static function maybe_enqueue_player() {
		if ( is_admin() ) {
			return;
		}
		if ( get_query_var( 'sv_learn' ) || is_singular( array( 'sv_course', 'sv_lesson', 'sv_quiz' ) ) ) {
			self::enqueue_player();
		}
	}

	public static function enqueue_player() {
		if ( self::$player_enqueued ) {
			return;
		}
		self::$player_enqueued = true;
		$ver = defined( 'SV_LMS_VERSION' ) ? SV_LMS_VERSION : '1.0.0';
		// Enqueued early (priority 5) so subset/order adjustments land
		// before the stepped-player script captures the question list.
		wp_enqueue_script( 'sv-replica-quiz-player', SV_LMS_URL . 'assets/js/sv-replica-quiz-player.js', array(), $ver, true );
		if ( wp_style_is( 'sv-lms', 'registered' ) || wp_style_is( 'sv-lms', 'enqueued' ) ) {
			wp_add_inline_style( 'sv-lms', self::player_css() );
		} else {
			wp_register_style( 'sv-replica-quiz-player', false, array(), $ver );
			wp_enqueue_style( 'sv-replica-quiz-player' );
			wp_add_inline_style( 'sv-replica-quiz-player', self::player_css() );
		}
	}

	private static function player_css() {
		return '.svr-q__desc{color:#555;margin:.25rem 0 .75rem}'
			. '.svr-q__img-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:.75rem}'
			. '.svr-q__img-card{display:block;border:2px solid #dcdcde;border-radius:10px;padding:.5rem;cursor:pointer;text-align:center}'
			. '.svr-q__img-card img{max-width:100%;height:auto;border-radius:6px}'
			. '.svr-q__img-card:has(input:checked){border-color:#0B3DFF;background:#eef2ff}'
			. '.svr-q__blank{display:inline-block;width:9rem;margin:0 .2rem}'
			. '.svr-q__match-row{display:flex;gap:.75rem;align-items:center;margin:.4rem 0}'
			. '.svr-q__match-left{flex:1;font-weight:600}'
			. '.svr-q__ordering{list-style:none;margin:0;padding:0}'
			. '.svr-q__ordering li{display:flex;gap:.5rem;align-items:center;border:1px solid #dcdcde;border-radius:8px;padding:.5rem .75rem;margin:.35rem 0;background:#fff;cursor:grab}'
			. '.svr-q__ordering li.is-dragging{opacity:.5}'
			. '.svr-q__ord-btns{margin-left:auto;display:flex;gap:.25rem}'
			. '.svr-q__count{color:#777;font-size:.85em}'
			. '.svr-q__required{color:#b32d2e}'
			. '.sv-quiz__q.svr-q--invalid{outline:2px solid #b32d2e;outline-offset:4px}';
	}

	/** Shuffled copy of 0..n-1 (option display order; values stay original). */
	private static function shuffled_indexes( $n, $avoid_identity = false ) {
		$idx = $n > 0 ? range( 0, $n - 1 ) : array();
		if ( $n > 1 ) {
			shuffle( $idx );
			if ( $avoid_identity && $idx === range( 0, $n - 1 ) ) {
				$idx = array_reverse( $idx );
			}
		}
		return $idx;
	}

	/**
	 * Render one question's controls (inside SV_Quiz::render_form's fieldset).
	 * Fields are named q_{id} (q_{id}[] for multi-value types).
	 */
	public static function render_question( $q ) {
		$q       = self::full_question( $q );
		$type    = $q['type'] ?? 'mcq';
		$qid     = (string) ( $q['id'] ?? '' );
		$name    = 'q_' . $qid;
		$quiz_id = self::quiz_id_for( $q );
		$settings = $quiz_id ? self::get_settings( $quiz_id ) : self::settings_defaults();
		$subset  = $quiz_id ? self::subset_ids( $quiz_id, get_current_user_id() ) : null;
		$in_subset = ( null === $subset || in_array( $qid, $subset, true ) );

		self::enqueue_player();

		$attrs = array(
			'data-svr-qtype'         => $type,
			'data-svr-required'      => ! empty( $q['required'] ) ? '1' : '0',
			'data-svr-multiple'      => ! empty( $q['multiple'] ) ? '1' : '0',
			'data-svr-in-subset'     => $in_subset ? '1' : '0',
			'data-svr-order'         => $settings['order'],
			'data-svr-layout'        => $settings['layout'],
			'data-svr-hide-number'   => ! empty( $settings['hide_question_number'] ) ? '1' : '0',
			'data-svr-display-points' => ! empty( $q['display_points'] ) ? '1' : '0',
			'data-svr-hide-time'     => ! empty( $settings['hide_time'] ) ? '1' : '0',
			'data-svr-feedback-mode' => $settings['feedback_mode'],
		);
		$attr_s = '';
		foreach ( $attrs as $k => $v ) {
			$attr_s .= ' ' . $k . '="' . esc_attr( $v ) . '"';
		}

		$required_attr = ! empty( $q['required'] ) ? ' required' : '';
		$req_mark      = ! empty( $q['required'] ) ? ' <span class="svr-q__required" aria-hidden="true">*</span>' : '';

		ob_start();
		echo '<div class="svr-q"' . $attr_s . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- attrs escaped above.
		if ( '' !== ( $q['description'] ?? '' ) ) {
			echo '<p class="svr-q__desc">' . esc_html( $q['description'] ) . $req_mark . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $req_mark is static markup.
		}

		switch ( $type ) {
			case 'mcq':
				$options = (array) ( $q['options'] ?? array() );
				$order   = ! empty( $q['randomize'] ) ? self::shuffled_indexes( count( $options ) ) : array_keys( $options );
				$multi   = ! empty( $q['multiple'] );
				foreach ( $order as $pos => $oi ) {
					printf(
						'<label class="sv-quiz__option"><input type="%s" name="%s" value="%d"%s> <span>%s</span></label>',
						$multi ? 'checkbox' : 'radio',
						esc_attr( $multi ? $name . '[]' : $name ),
						(int) $oi,
						( ! $multi && 0 === $pos ) ? $required_attr : '', // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static string.
						esc_html( $options[ $oi ] )
					);
				}
				break;

			case 'image':
				$options = (array) ( $q['options'] ?? array() );
				$images  = (array) ( $q['option_images'] ?? array() );
				$order   = ! empty( $q['randomize'] ) ? self::shuffled_indexes( count( $options ) ) : array_keys( $options );
				$multi   = ! empty( $q['multiple'] );
				echo '<div class="svr-q__img-grid">';
				foreach ( $order as $pos => $oi ) {
					$img_id = (int) ( $images[ $oi ] ?? 0 );
					$url    = $img_id ? wp_get_attachment_image_url( $img_id, 'medium' ) : '';
					echo '<label class="svr-q__img-card">';
					printf(
						'<input type="%s" name="%s" value="%d"%s>',
						$multi ? 'checkbox' : 'radio',
						esc_attr( $multi ? $name . '[]' : $name ),
						(int) $oi,
						( ! $multi && 0 === $pos ) ? $required_attr : '' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static string.
					);
					if ( $url ) {
						echo '<img src="' . esc_url( $url ) . '" alt="' . esc_attr( $options[ $oi ] ) . '" loading="lazy">';
					}
					echo '<span>' . esc_html( $options[ $oi ] ) . '</span></label>';
				}
				echo '</div>';
				break;

			case 'truefalse':
				printf( '<label class="sv-quiz__option"><input type="radio" name="%s" value="true"%s> <span>%s</span></label>', esc_attr( $name ), $required_attr, esc_html__( 'True', 'skillzversity-lms' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				printf( '<label class="sv-quiz__option"><input type="radio" name="%s" value="false"> <span>%s</span></label>', esc_attr( $name ), esc_html__( 'False', 'skillzversity-lms' ) );
				break;

			case 'short':
				$limit = (int) ( $q['char_limit'] ?? 0 ) ?: (int) $settings['short_char_limit'];
				printf(
					'<input type="text" class="svr-q__short" name="%s" maxlength="%d"%s placeholder="%s">',
					esc_attr( $name ),
					$limit > 0 ? $limit : 100000,
					$required_attr, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static string.
					esc_attr__( 'Write your answer…', 'skillzversity-lms' )
				);
				if ( $limit > 0 ) {
					echo ' <span class="svr-q__count" data-svr-char-count>0 / ' . esc_html( $limit ) . '</span>';
				}
				break;

			case 'essay':
				$limit = (int) ( $q['char_limit'] ?? 0 ) ?: (int) $settings['essay_char_limit'];
				printf(
					'<textarea class="svr-q__essay" name="%s" rows="6" maxlength="%d"%s placeholder="%s"></textarea>',
					esc_attr( $name ),
					$limit > 0 ? $limit : 100000,
					$required_attr, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static string.
					esc_attr__( 'Write your answer…', 'skillzversity-lms' )
				);
				if ( $limit > 0 ) {
					echo ' <span class="svr-q__count" data-svr-char-count>0 / ' . esc_html( $limit ) . '</span>';
				}
				break;

			case 'fillblank':
				$parts = explode( '{blank}', (string) ( $q['question'] ?? '' ) );
				echo '<p class="svr-q__fill">';
				foreach ( $parts as $i => $part ) {
					echo esc_html( $part );
					if ( $i < count( $parts ) - 1 ) {
						printf(
							'<input type="text" class="svr-q__blank" name="%s" aria-label="%s"%s>',
							esc_attr( $name . '[]' ),
							/* translators: %d: blank number */
							esc_attr( sprintf( __( 'Blank %d', 'skillzversity-lms' ), $i + 1 ) ),
							$required_attr // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static string.
						);
					}
				}
				echo '</p>';
				break;

			case 'matching':
				$pairs  = (array) ( $q['pairs'] ?? array() );
				$rights = self::shuffled_indexes( count( $pairs ), true );
				foreach ( $pairs as $i => $pair ) {
					echo '<div class="svr-q__match-row"><span class="svr-q__match-left">' . esc_html( $pair['left'] ) . '</span>';
					printf( '<select name="%s" aria-label="%s"%s>', esc_attr( $name . '[]' ), esc_attr( $pair['left'] ), $required_attr ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					echo '<option value="">' . esc_html__( 'Choose…', 'skillzversity-lms' ) . '</option>';
					foreach ( $rights as $ri ) {
						echo '<option value="' . (int) $ri . '">' . esc_html( $pairs[ $ri ]['right'] ) . '</option>';
					}
					echo '</select></div>';
				}
				break;

			case 'ordering':
				$items = (array) ( $q['items'] ?? array() );
				$order = self::shuffled_indexes( count( $items ), true );
				echo '<p class="svr-q__desc">' . esc_html__( 'Drag to reorder, or use the arrows.', 'skillzversity-lms' ) . '</p>';
				echo '<ul class="svr-q__ordering" data-svr-ordering>';
				foreach ( $order as $oi ) {
					printf(
						'<li draggable="true" data-index="%d"><span class="svr-q__ord-text">%s</span><input type="hidden" name="%s" value="%d"><span class="svr-q__ord-btns"><button type="button" data-svr-ord-up aria-label="%s">↑</button><button type="button" data-svr-ord-down aria-label="%s">↓</button></span></li>',
						(int) $oi,
						esc_html( $items[ $oi ] ),
						esc_attr( $name . '[]' ),
						(int) $oi,
						esc_attr__( 'Move up', 'skillzversity-lms' ),
						esc_attr__( 'Move down', 'skillzversity-lms' )
					);
				}
				echo '</ul>';
				break;
		}

		echo '</div>';
		return ob_get_clean();
	}

	// ---------------------------------------------------------------------
	// Import
	// ---------------------------------------------------------------------

	/** Lenient mapper: our schema + common Tutor-ish keys → raw question. */
	public static function map_import_question( $raw ) {
		if ( ! is_array( $raw ) ) {
			return null;
		}
		$type = self::normalize_type( $raw['type'] ?? ( $raw['question_type'] ?? ( $raw['question_type_name'] ?? 'mcq' ) ) );
		$q    = array(
			'type'        => $type,
			'question'    => $raw['question'] ?? ( $raw['question_title'] ?? ( $raw['title'] ?? ( $raw['text'] ?? '' ) ) ),
			'description' => $raw['description'] ?? ( $raw['question_description'] ?? '' ),
			'points'      => $raw['points'] ?? ( $raw['question_mark'] ?? ( $raw['mark'] ?? ( $raw['score'] ?? 1 ) ) ),
			'explanation' => $raw['explanation'] ?? ( $raw['answer_explanation'] ?? '' ),
			'required'    => $raw['required'] ?? ( $raw['answer_required'] ?? 0 ),
			'randomize'   => $raw['randomize'] ?? 0,
		);

		$raw_options = $raw['options'] ?? ( $raw['choices'] ?? ( $raw['question_answers'] ?? null ) );
		if ( null === $raw_options && isset( $raw['answers'] ) && is_array( $raw['answers'] ) && isset( $raw['answers'][0] ) && is_array( $raw['answers'][0] ) ) {
			$raw_options = $raw['answers'];
		}
		$options = array();
		$answers = array();
		foreach ( (array) $raw_options as $i => $opt ) {
			if ( is_array( $opt ) ) {
				$options[] = array(
					'text'     => $opt['text'] ?? ( $opt['answer_title'] ?? ( $opt['title'] ?? ( $opt['option'] ?? '' ) ) ),
					'image_id' => $opt['image_id'] ?? ( $opt['image'] ?? ( $opt['attachment_id'] ?? 0 ) ),
				);
				if ( ! empty( $opt['is_correct'] ) || ! empty( $opt['correct'] ) ) {
					$answers[] = $i;
				}
			} else {
				$options[] = (string) $opt;
			}
		}
		$q['options'] = $options;

		$answer = $raw['answer'] ?? ( $raw['correct_answer'] ?? null );
		if ( is_array( $answer ) ) {
			foreach ( $answer as $a ) {
				$answers[] = is_numeric( $a ) ? (int) $a : self::find_option_index( $options, (string) $a );
			}
		} elseif ( null !== $answer && in_array( $type, array( 'mcq', 'image' ), true ) ) {
			$answers[] = is_numeric( $answer ) ? (int) $answer : self::find_option_index( $options, (string) $answer );
		}
		$answers = array_values( array_filter( array_unique( array_map( 'absint', $answers ) ), function ( $a ) use ( $options ) {
			return $a < count( $options );
		} ) );
		if ( $answers ) {
			$q['answers']  = $answers;
			$q['answer']   = $answers[0];
			$q['multiple'] = count( $answers ) > 1 ? 1 : ( ! empty( $raw['multiple'] ) ? 1 : 0 );
		} elseif ( null !== $answer ) {
			$q['answer'] = $answer;
		}

		if ( isset( $raw['accepted'] ) ) {
			$q['accepted'] = (array) $raw['accepted'];
		} elseif ( 'short' === $type && isset( $raw['accepted_answers'] ) ) {
			$q['accepted'] = (array) $raw['accepted_answers'];
		}
		if ( isset( $raw['blanks'] ) ) {
			$q['blanks'] = $raw['blanks'];
		} elseif ( 'fillblank' === $type && isset( $raw['accepted_answers'] ) ) {
			$aa = $raw['accepted_answers'];
			$q['blanks'] = ( isset( $aa[0] ) && is_array( $aa[0] ) ) ? $aa : array( (array) $aa );
		}
		$raw_pairs = $raw['pairs'] ?? ( $raw['matches'] ?? ( $raw['matching'] ?? null ) );
		if ( is_array( $raw_pairs ) ) {
			$pairs = array();
			foreach ( $raw_pairs as $pair ) {
				if ( is_array( $pair ) ) {
					$pairs[] = array(
						'left'  => $pair['left'] ?? ( $pair['question'] ?? ( $pair[0] ?? '' ) ),
						'right' => $pair['right'] ?? ( $pair['answer'] ?? ( $pair[1] ?? '' ) ),
					);
				}
			}
			$q['pairs'] = $pairs;
		}
		$raw_items = $raw['items'] ?? ( $raw['ordering'] ?? ( $raw['order'] ?? null ) );
		if ( is_array( $raw_items ) ) {
			$q['items'] = $raw_items;
		}
		return $q;
	}

	private static function find_option_index( $options, $text ) {
		foreach ( $options as $i => $opt ) {
			$label = is_array( $opt ) ? ( $opt['text'] ?? '' ) : (string) $opt;
			if ( self::normalize_text( $label ) === self::normalize_text( $text ) ) {
				return $i;
			}
		}
		return 0;
	}

	/** AJAX: import a quiz from JSON into a course topic. */
	public static function ajax_import() {
		SV_Replica_Core::check_ajax( 'sv_manage_courses' );
		$course_id = isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in check_ajax.
		if ( ! $course_id || ! SV_Replica_Core::can_manage_course( $course_id ) ) {
			SV_Replica_Core::json_err( __( 'Course not found or not yours to edit.', 'skillzversity-lms' ), 403 );
		}
		$json = isset( $_POST['json'] ) ? wp_unslash( $_POST['json'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.NonceVerification.Missing -- JSON decoded + sanitized below; nonce verified in check_ajax.
		$data = json_decode( (string) $json, true );
		if ( ! is_array( $data ) ) {
			SV_Replica_Core::json_err( __( 'That file is not valid JSON.', 'skillzversity-lms' ) );
		}
		$raw_questions = $data['questions'] ?? ( $data['quiz']['questions'] ?? $data );
		$title = sanitize_text_field( $data['title'] ?? ( $data['quiz_title'] ?? ( $data['quiz']['title'] ?? __( 'Imported Quiz', 'skillzversity-lms' ) ) ) );

		$mapped = array();
		foreach ( (array) $raw_questions as $raw ) {
			$m = self::map_import_question( $raw );
			if ( $m ) {
				$mapped[] = $m;
			}
		}
		$questions = self::sanitize_questions( $mapped );
		if ( ! $questions ) {
			SV_Replica_Core::json_err( __( 'No questions were found in that file.', 'skillzversity-lms' ) );
		}

		$quiz_id = wp_insert_post( array(
			'post_type'   => 'sv_quiz',
			'post_status' => 'publish',
			'post_title'  => $title,
			'post_author' => get_current_user_id(),
		), true );
		if ( is_wp_error( $quiz_id ) ) {
			SV_Replica_Core::json_err( $quiz_id->get_error_message() );
		}
		update_post_meta( $quiz_id, '_sv_course_id', $course_id );
		update_post_meta( $quiz_id, '_sv_questions', wp_json_encode( $questions ) );
		self::save_settings( $quiz_id, is_array( $data['settings'] ?? null ) ? $data['settings'] : array() );

		// Append to the requested topic (or the first / a new one).
		$topic_id   = isset( $_POST['topic_id'] ) ? sanitize_key( wp_unslash( $_POST['topic_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in check_ajax.
		$curriculum = SV_CPT::get_curriculum( $course_id );
		$placed     = false;
		foreach ( $curriculum as $i => $topic ) {
			if ( $topic_id && $topic['id'] !== $topic_id ) {
				continue;
			}
			$curriculum[ $i ]['items'][] = array( 'type' => 'quiz', 'id' => (int) $quiz_id );
			$placed = true;
			break;
		}
		if ( ! $placed ) {
			$curriculum[] = array(
				'id'      => wp_generate_uuid4(),
				'title'   => __( 'Imported', 'skillzversity-lms' ),
				'summary' => '',
				'items'   => array( array( 'type' => 'quiz', 'id' => (int) $quiz_id ) ),
			);
		}
		$curriculum = SV_CPT::save_curriculum( $course_id, $curriculum );

		SV_Replica_Core::json_ok(
			array(
				'quiz_id'    => (int) $quiz_id,
				'title'      => $title,
				'questions'  => count( $questions ),
				'curriculum' => $curriculum,
			),
			sprintf(
				/* translators: %d: question count */
				__( 'Quiz imported with %d questions.', 'skillzversity-lms' ),
				count( $questions )
			)
		);
	}

	/** Editor payload for one quiz (used by the builder). */
	public static function quiz_payload( $quiz_id ) {
		return array(
			'id'        => (int) $quiz_id,
			'title'     => get_the_title( $quiz_id ),
			'questions' => SV_CPT::get_questions( $quiz_id ),
			'settings'  => self::get_settings( $quiz_id ),
		);
	}
}
