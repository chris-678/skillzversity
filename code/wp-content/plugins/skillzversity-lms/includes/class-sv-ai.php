<?php
/**
 * AI module: Gemini (default), OpenAI and Claude providers.
 *
 * Keys live in wp_options (sv_ai_api_key) — never hardcoded.
 * All failures return WP_Error so the LMS keeps working without AI.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_AI {

	const RATE_LIMIT_PER_HOUR = 20;

	/**
	 * Minimum stripped lesson-text length for AI features to answer from.
	 * Below this, summarize/explain/tutor abstain honestly instead of
	 * inventing content from the lesson title (QA AI-2/AI-3, 2026-12-18:
	 * ~98% of lessons are video-only with near-zero written text).
	 */
	const MIN_CONTEXT_CHARS = 300;

	public static function settings() {
		// Unified settings (Advanced → AI Studio) are the source of truth;
		// legacy sv_ai_* options remain the fallback.
		if ( class_exists( 'SV_Settings' ) ) {
			$provider = (string) SV_Settings::get( 'ai_provider', 'gemini' );
			if ( 'anthropic' === $provider ) {
				$provider = 'claude';
			}
			$master = SV_Settings::bool( 'ai_enable', true );
			return array(
				'provider'       => $provider,
				'api_key'        => (string) SV_Settings::get( 'ai_api_key', '' ),
				'model'          => (string) SV_Settings::get( 'ai_model', '' ),
				'enable_tutor'   => $master && SV_Settings::bool( 'ai_enable_tutor', true ),
				'enable_summary' => $master && SV_Settings::bool( 'ai_enable_summary', true ),
				'enable_quiz'    => $master && SV_Settings::bool( 'ai_enable_quiz', true ),
				'enable_outline' => $master && SV_Settings::bool( 'ai_enable_outline', true ),
				'enable_grading' => $master && SV_Settings::bool( 'ai_enable_grading', true ),
			);
		}
		return array(
			'provider'       => get_option( 'sv_ai_provider', 'gemini' ),
			'api_key'        => (string) get_option( 'sv_ai_api_key', '' ),
			'model'          => (string) get_option( 'sv_ai_model', '' ),
			'enable_tutor'   => (bool) get_option( 'sv_ai_enable_tutor', 1 ),
			'enable_summary' => (bool) get_option( 'sv_ai_enable_summary', 1 ),
			'enable_quiz'    => (bool) get_option( 'sv_ai_enable_quiz', 1 ),
			'enable_outline' => (bool) get_option( 'sv_ai_enable_outline', 1 ),
			'enable_grading' => (bool) get_option( 'sv_ai_enable_grading', 1 ),
		);
	}

	public static function is_available() {
		$s = self::settings();
		return $s['provider'] !== 'none' && $s['api_key'] !== '';
	}

	public static function default_model( $provider ) {
		switch ( $provider ) {
			case 'openai':
				return 'gpt-4o-mini';
			case 'claude':
				return 'claude-3-5-haiku-latest';
			default:
				return 'gemini-3.5-flash-lite';
		}
	}

	// ---------------------------------------------------------------------
	// Rate limiting (transient per user)
	// ---------------------------------------------------------------------

	public static function check_rate_limit( $user_id ) {
		if ( ! $user_id ) {
			return new WP_Error( 'sv_ai_auth', __( 'Please log in to use AI features.', 'skillzversity-lms' ) );
		}
		$key   = 'sv_ai_calls_' . (int) $user_id;
		$count = (int) get_transient( $key );
		if ( $count >= self::RATE_LIMIT_PER_HOUR ) {
			return new WP_Error( 'sv_ai_rate', __( 'AI is unavailable right now — hourly limit reached. Please try again later.', 'skillzversity-lms' ) );
		}
		set_transient( $key, $count + 1, HOUR_IN_SECONDS );
		return true;
	}

	// ---------------------------------------------------------------------
	// Provider calls
	// ---------------------------------------------------------------------

	/**
	 * Send a prompt to the configured provider.
	 * @return string|WP_Error plain-text reply
	 */
	public static function complete( $prompt, $system = '' ) {
		$s = self::settings();
		if ( $s['provider'] === 'none' || $s['api_key'] === '' ) {
			return new WP_Error( 'sv_ai_unavailable', __( 'AI is unavailable right now.', 'skillzversity-lms' ) );
		}
		$model = $s['model'] !== '' ? $s['model'] : self::default_model( $s['provider'] );

		switch ( $s['provider'] ) {
			case 'openai':
				return self::call_openai( $s['api_key'], $model, $prompt, $system );
			case 'claude':
				return self::call_claude( $s['api_key'], $model, $prompt, $system );
			default:
				return self::call_gemini( $s['api_key'], $model, $prompt, $system );
		}
	}

	/** Gemini models tried in order when the configured one is retired/overloaded. */
	private static function gemini_fallback_models( $model ) {
		$model = preg_replace( '#^models/#', '', trim( (string) $model ) );
		$chain = array( $model, 'gemini-3.5-flash-lite', 'gemini-flash-lite-latest', 'gemini-3.1-flash-lite' );
		return array_values( array_unique( array_filter( $chain ) ) );
	}

	private static function call_gemini( $api_key, $model, $prompt, $system ) {
		$body = array(
			'contents'         => array( array( 'parts' => array( array( 'text' => $prompt ) ) ) ),
			'generationConfig' => array( 'temperature' => 0.4, 'maxOutputTokens' => 4096 ),
		);
		if ( $system !== '' ) {
			$body['systemInstruction'] = array( 'parts' => array( array( 'text' => $system ) ) );
		}
		$last_error = null;
		foreach ( self::gemini_fallback_models( $model ) as $candidate ) {
			$url      = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode( $candidate ) . ':generateContent';
			$response = wp_remote_post( $url, array(
				'timeout' => 60,
				'headers' => array(
					'Content-Type'   => 'application/json',
					'x-goog-api-key' => $api_key,
				),
				'body'    => wp_json_encode( $body ),
			) );
			$result = self::parse_response( $response, function ( $data ) {
				$parts = $data['candidates'][0]['content']['parts'] ?? array();
				$text  = '';
				foreach ( (array) $parts as $part ) {
					if ( ! empty( $part['thought'] ) ) {
						continue; // Skip model reasoning parts.
					}
					$text .= (string) ( $part['text'] ?? '' );
				}
				return '' !== $text ? $text : null;
			} );
			if ( ! is_wp_error( $result ) ) {
				return $result;
			}
			$last_error = $result;
			// Only model-availability failures fall through to the next model;
			// auth/quota errors would fail identically on every model.
			$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			if ( ! is_wp_error( $response ) && ! in_array( $code, array( 404, 500, 503 ), true ) ) {
				break;
			}
		}
		return $last_error ?: new WP_Error( 'sv_ai_error', __( 'AI is unavailable right now.', 'skillzversity-lms' ) );
	}

	private static function call_openai( $api_key, $model, $prompt, $system ) {
		$messages = array();
		if ( $system !== '' ) {
			$messages[] = array( 'role' => 'system', 'content' => $system );
		}
		$messages[] = array( 'role' => 'user', 'content' => $prompt );
		$response = wp_remote_post( 'https://api.openai.com/v1/chat/completions', array(
			'timeout' => 60,
			'headers' => array(
				'Content-Type'  => 'application/json',
				'Authorization' => 'Bearer ' . $api_key,
			),
			'body'    => wp_json_encode( array(
				'model'       => $model,
				'messages'    => $messages,
				'temperature' => 0.4,
				'max_tokens'  => 2048,
			) ),
		) );
		return self::parse_response( $response, function ( $data ) {
			return $data['choices'][0]['message']['content'] ?? null;
		} );
	}

	private static function call_claude( $api_key, $model, $prompt, $system ) {
		$body = array(
			'model'      => $model,
			'max_tokens' => 2048,
			'messages'   => array( array( 'role' => 'user', 'content' => $prompt ) ),
		);
		if ( $system !== '' ) {
			$body['system'] = $system;
		}
		$response = wp_remote_post( 'https://api.anthropic.com/v1/messages', array(
			'timeout' => 60,
			'headers' => array(
				'Content-Type'      => 'application/json',
				'x-api-key'         => $api_key,
				'anthropic-version' => '2023-06-01',
			),
			'body'    => wp_json_encode( $body ),
		) );
		return self::parse_response( $response, function ( $data ) {
			return $data['content'][0]['text'] ?? null;
		} );
	}

	private static function parse_response( $response, $extractor ) {
		if ( is_wp_error( $response ) ) {
			error_log( '[Skillzversity AI] Transport error: ' . $response->get_error_message() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return new WP_Error( 'sv_ai_error', __( 'AI is unavailable right now.', 'skillzversity-lms' ) );
		}
		$code = wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			$err_data = json_decode( wp_remote_retrieve_body( $response ), true );
			$err_msg  = is_array( $err_data ) ? ( $err_data['error']['message'] ?? '' ) : '';
			error_log( '[Skillzversity AI] Provider error HTTP ' . $code . ': ' . substr( (string) $err_msg, 0, 300 ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
		if ( $code === 429 ) {
			return new WP_Error( 'sv_ai_quota', __( 'AI is unavailable right now — provider quota reached. Please try again later.', 'skillzversity-lms' ) );
		}
		if ( $code < 200 || $code >= 300 ) {
			return new WP_Error( 'sv_ai_error', __( 'AI is unavailable right now.', 'skillzversity-lms' ) );
		}
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		$text = is_array( $data ) ? call_user_func( $extractor, $data ) : null;
		if ( ! is_string( $text ) || trim( $text ) === '' ) {
			return new WP_Error( 'sv_ai_empty', __( 'AI is unavailable right now.', 'skillzversity-lms' ) );
		}
		return trim( $text );
	}

	// ---------------------------------------------------------------------
	// Features
	// ---------------------------------------------------------------------

	/** Stripped written text of a lesson (the only groundable material). */
	private static function lesson_text( $lesson_id ) {
		$lesson = get_post( $lesson_id );
		if ( ! $lesson ) {
			return '';
		}
		return trim( wp_strip_all_tags( (string) $lesson->post_content ) );
	}

	/** True when the lesson has enough written text to ground AI answers. */
	private static function has_groundable_text( $lesson_id ) {
		return mb_strlen( self::lesson_text( $lesson_id ) ) >= self::MIN_CONTEXT_CHARS;
	}

	/**
	 * Honest abstention for video/thin lessons (AI-2/AI-3). Returned to
	 * the student as-is; never cached, never sent to the model.
	 */
	private static function thin_lesson_message( $lesson_id, $kind ) {
		$has_video = '' !== (string) get_post_meta( $lesson_id, '_sv_video_url', true );
		if ( 'summary' === $kind ) {
			return $has_video
				? __( 'This is a video lesson without a written transcript yet, so an AI summary is not available for it. Watch the video segment — that is the source for this lesson.', 'skillzversity-lms' )
				: __( 'This lesson does not have enough written material for an AI summary yet. Please work through the lesson content itself.', 'skillzversity-lms' );
		}
		if ( 'explain' === $kind ) {
			return $has_video
				? __( 'This is a video lesson without a written transcript yet, so a simplified AI explanation is not available for it. Watch the video segment — that is the source for this lesson.', 'skillzversity-lms' )
				: __( 'This lesson does not have enough written material for a simplified AI explanation yet. Please work through the lesson content itself.', 'skillzversity-lms' );
		}
		return $has_video
			? __( "I can't read this lesson's video content yet — it has no written transcript I can learn from, so I can't answer questions about it honestly. Try re-watching the segment you're stuck on and checking any written resources attached to the lesson. You can also ask in the community with the lesson name and what you tried.", 'skillzversity-lms' )
			: __( "This lesson has very little written material, so I can't answer questions about it honestly yet. Please work through the lesson content itself, and ask in the community with the lesson name if you're stuck.", 'skillzversity-lms' );
	}

	private static function lesson_context( $lesson_id, $max_chars = 6000 ) {
		$lesson = get_post( $lesson_id );
		if ( ! $lesson ) {
			return '';
		}
		$text = self::lesson_text( $lesson_id );
		if ( mb_strlen( $text ) > $max_chars ) {
			$text = mb_substr( $text, 0, $max_chars );
		}
		return "Lesson title: {$lesson->post_title}\n\nLesson content:\n{$text}";
	}

	/** @return string|WP_Error */
	public static function tutor_answer( $lesson_id, $question, $user_id = 0 ) {
		$s = self::settings();
		if ( ! $s['enable_tutor'] ) {
			return new WP_Error( 'sv_ai_disabled', __( 'AI is unavailable right now.', 'skillzversity-lms' ) );
		}
		// AI-3 interim honesty: with no groundable text the tutor can only
		// refuse generically or invent. Say plainly that video lessons
		// can't be read yet (no model call, no rate-limit burn) until a
		// transcript pipeline exists.
		if ( ! self::has_groundable_text( $lesson_id ) ) {
			return self::thin_lesson_message( $lesson_id, 'tutor' );
		}
		if ( $user_id ) {
			$limit = self::check_rate_limit( $user_id );
			if ( is_wp_error( $limit ) ) {
				return $limit;
			}
		}
		$system = 'You are a friendly, encouraging tutor for Skillzversity students. Answer ONLY using the lesson context provided. If the answer is not in the lesson, say so kindly and suggest what to review. Keep answers clear and concise. Use simple formatting.';
		$prompt = self::lesson_context( $lesson_id ) . "\n\nStudent question: " . sanitize_textarea_field( $question );
		return self::complete( $prompt, $system );
	}

	/** @return string|WP_Error cached in postmeta, versioned by lesson post_modified */
	public static function summarize( $lesson_id, $user_id = 0 ) {
		$s = self::settings();
		if ( ! $s['enable_summary'] ) {
			return new WP_Error( 'sv_ai_disabled', __( 'AI is unavailable right now.', 'skillzversity-lms' ) );
		}
		// AI-2: never summarize from a title alone. Thin/video lessons get
		// an honest abstention, and any stale cached fabrication is dropped.
		if ( ! self::has_groundable_text( $lesson_id ) ) {
			delete_post_meta( $lesson_id, '_sv_ai_summary' );
			delete_post_meta( $lesson_id, '_sv_ai_summary_version' );
			return self::thin_lesson_message( $lesson_id, 'summary' );
		}
		$lesson  = get_post( $lesson_id );
		$version = $lesson ? (string) $lesson->post_modified : '';
		$cached  = get_post_meta( $lesson_id, '_sv_ai_summary', true );
		if ( is_string( $cached ) && $cached !== '' && (string) get_post_meta( $lesson_id, '_sv_ai_summary_version', true ) === $version ) {
			return $cached;
		}
		if ( $user_id ) {
			$limit = self::check_rate_limit( $user_id );
			if ( is_wp_error( $limit ) ) {
				return $limit;
			}
		}
		$result = self::complete(
			self::lesson_context( $lesson_id ) . "\n\nSummarize this lesson in 5-8 short bullet points a student can revise from. Start with one sentence on what the lesson teaches.",
			'You summarize lessons accurately and concisely for students. Use ONLY the lesson content provided; if the content does not actually cover a topic, leave it out instead of inventing material.'
		);
		if ( ! is_wp_error( $result ) ) {
			update_post_meta( $lesson_id, '_sv_ai_summary', $result );
			update_post_meta( $lesson_id, '_sv_ai_summary_version', $version );
		}
		return $result;
	}

	/** @return string|WP_Error cached in postmeta, versioned by lesson post_modified */
	public static function explain_simpler( $lesson_id, $user_id = 0 ) {
		$s = self::settings();
		if ( ! $s['enable_summary'] ) {
			return new WP_Error( 'sv_ai_disabled', __( 'AI is unavailable right now.', 'skillzversity-lms' ) );
		}
		// AI-2: same abstention + cache-versioning rule as summarize().
		if ( ! self::has_groundable_text( $lesson_id ) ) {
			delete_post_meta( $lesson_id, '_sv_ai_explain' );
			delete_post_meta( $lesson_id, '_sv_ai_explain_version' );
			return self::thin_lesson_message( $lesson_id, 'explain' );
		}
		$lesson  = get_post( $lesson_id );
		$version = $lesson ? (string) $lesson->post_modified : '';
		$cached  = get_post_meta( $lesson_id, '_sv_ai_explain', true );
		if ( is_string( $cached ) && $cached !== '' && (string) get_post_meta( $lesson_id, '_sv_ai_explain_version', true ) === $version ) {
			return $cached;
		}
		if ( $user_id ) {
			$limit = self::check_rate_limit( $user_id );
			if ( is_wp_error( $limit ) ) {
				return $limit;
			}
		}
		$result = self::complete(
			self::lesson_context( $lesson_id ) . "\n\nExplain this lesson in very simple language, as if teaching a complete beginner. Use one everyday analogy. Keep it under 250 words.",
			'You explain complex topics simply and warmly. Use ONLY the lesson content provided; if the content does not actually cover a topic, leave it out instead of inventing material.'
		);
		if ( ! is_wp_error( $result ) ) {
			update_post_meta( $lesson_id, '_sv_ai_explain', $result );
			update_post_meta( $lesson_id, '_sv_ai_explain_version', $version );
		}
		return $result;
	}

	/**
	 * Generate quiz questions from lesson text.
	 * @return array|WP_Error questions in SV quiz format
	 */
	public static function generate_quiz( $lesson_text, $count = 5, $user_id = 0 ) {
		$s = self::settings();
		if ( ! $s['enable_quiz'] ) {
			return new WP_Error( 'sv_ai_disabled', __( 'AI is unavailable right now.', 'skillzversity-lms' ) );
		}
		if ( $user_id ) {
			$limit = self::check_rate_limit( $user_id );
			if ( is_wp_error( $limit ) ) {
				return $limit;
			}
		}
		$count = max( 1, min( 20, (int) $count ) );
		$text  = mb_substr( wp_strip_all_tags( (string) $lesson_text ), 0, 8000 );
		$prompt = "Create {$count} multiple-choice quiz questions from the text below. Return ONLY a JSON array. Each item: {\"type\":\"mcq\",\"question\":\"...\",\"options\":[\"A\",\"B\",\"C\",\"D\"],\"answer\":0,\"points\":1,\"explanation\":\"...\"} where answer is the 0-based index of the correct option.\n\nText:\n{$text}";
		$result = self::complete( $prompt, 'You create fair, clear quiz questions. Output valid JSON only, no markdown fences.' );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$questions = self::extract_json_array( $result );
		if ( ! is_array( $questions ) || empty( $questions ) ) {
			return new WP_Error( 'sv_ai_parse', __( 'AI returned an unreadable quiz. Please try again.', 'skillzversity-lms' ) );
		}
		return SV_CPT::sanitize_questions( $questions );
	}

	/**
	 * Generate a course outline.
	 * @return array|WP_Error [{title, lessons:[string]}]
	 */
	public static function course_outline( $topic, $level = 'beginner', $user_id = 0 ) {
		$s = self::settings();
		if ( ! $s['enable_outline'] ) {
			return new WP_Error( 'sv_ai_disabled', __( 'AI is unavailable right now.', 'skillzversity-lms' ) );
		}
		if ( $user_id ) {
			$limit = self::check_rate_limit( $user_id );
			if ( is_wp_error( $limit ) ) {
				return $limit;
			}
		}
		$topic = sanitize_text_field( $topic );
		$level = sanitize_text_field( $level );
		$prompt = "Design a course outline on \"{$topic}\" for {$level} learners. Return ONLY a JSON array of 4-6 topics. Each item: {\"title\":\"Topic title\",\"lessons\":[\"Lesson 1\",\"Lesson 2\",\"Lesson 3\"]}. No markdown fences.";
		$result = self::complete( $prompt, 'You are an expert instructional designer. Output valid JSON only.' );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$outline = self::extract_json_array( $result );
		if ( ! is_array( $outline ) || empty( $outline ) ) {
			return new WP_Error( 'sv_ai_parse', __( 'AI returned an unreadable outline. Please try again.', 'skillzversity-lms' ) );
		}
		$clean = array();
		foreach ( $outline as $topic_row ) {
			if ( ! is_array( $topic_row ) ) {
				continue;
			}
			$lessons = array();
			foreach ( (array) ( $topic_row['lessons'] ?? array() ) as $lesson_title ) {
				$lessons[] = sanitize_text_field( $lesson_title );
			}
			$clean[] = array(
				'title'   => sanitize_text_field( $topic_row['title'] ?? '' ),
				'lessons' => $lessons,
			);
		}
		return $clean;
	}

	/**
	 * Grade a short answer with AI.
	 * @return array{score_percent:float,feedback:string}|WP_Error
	 */
	public static function grade_short_answer( $question, $expected, $student_answer ) {
		$s = self::settings();
		if ( ! $s['enable_grading'] || ! self::is_available() ) {
			return new WP_Error( 'sv_ai_unavailable', __( 'AI is unavailable right now.', 'skillzversity-lms' ) );
		}
		$prompt = "Grade this short answer fairly.\nQuestion: " . sanitize_textarea_field( $question )
			. "\nExpected answer / key points: " . sanitize_textarea_field( (string) $expected )
			. "\nStudent answer: " . sanitize_textarea_field( (string) $student_answer )
			. "\nReturn ONLY JSON: {\"score_percent\": 0-100, \"feedback\": \"one or two sentences\"}";
		$result = self::complete( $prompt, 'You grade student answers fairly against the expected key points. Output valid JSON only.' );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$decoded = json_decode( self::strip_fences( $result ), true );
		if ( ! is_array( $decoded ) || ! isset( $decoded['score_percent'] ) ) {
			return new WP_Error( 'sv_ai_parse', __( 'AI grading failed.', 'skillzversity-lms' ) );
		}
		return array(
			'score_percent' => max( 0, min( 100, (float) $decoded['score_percent'] ) ),
			'feedback'      => sanitize_textarea_field( $decoded['feedback'] ?? '' ),
		);
	}

	/**
	 * Recommend courses: category-based from enrollments + popular fallback.
	 * AI is optional; this deterministic fallback always works.
	 * @return WP_Post[]
	 */
	public static function recommend( $user_id, $limit = 6 ) {
		$enrolled_ids = array();
		$term_ids     = array();
		foreach ( SV_Enrollment::my_courses( $user_id ) as $row ) {
			$enrolled_ids[] = (int) $row->course_id;
			$terms = wp_get_post_terms( $row->course_id, 'sv_course_category', array( 'fields' => 'ids' ) );
			if ( ! is_wp_error( $terms ) ) {
				$term_ids = array_merge( $term_ids, $terms );
			}
		}
		$args = array(
			'post_type'      => 'sv_course',
			'post_status'    => 'publish',
			'posts_per_page' => (int) $limit,
			'post__not_in'   => $enrolled_ids ?: array( 0 ),
		);
		if ( ! empty( $term_ids ) ) {
			$args['tax_query'] = array( array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
				'taxonomy' => 'sv_course_category',
				'field'    => 'term_id',
				'terms'    => array_unique( $term_ids ),
			) );
		}
		$posts = get_posts( $args );
		if ( count( $posts ) < $limit ) {
			$more = get_posts( array(
				'post_type'      => 'sv_course',
				'post_status'    => 'publish',
				'posts_per_page' => (int) $limit,
				'post__not_in'   => array_merge( $enrolled_ids, wp_list_pluck( $posts, 'ID' ) ) ?: array( 0 ),
				'orderby'        => 'date',
				'order'          => 'DESC',
			) );
			$posts = array_merge( $posts, $more );
		}
		return array_slice( $posts, 0, $limit );
	}

	// ---------------------------------------------------------------------
	// JSON helpers
	// ---------------------------------------------------------------------

	public static function strip_fences( $text ) {
		$text = trim( (string) $text );
		$text = preg_replace( '/^```(?:json)?\s*/i', '', $text );
		$text = preg_replace( '/\s*```$/', '', $text );
		return trim( $text );
	}

	public static function extract_json_array( $text ) {
		$clean = self::strip_fences( $text );
		$decoded = json_decode( $clean, true );
		if ( is_array( $decoded ) ) {
			return $decoded;
		}
		$start = strpos( $clean, '[' );
		$end   = strrpos( $clean, ']' );
		if ( $start !== false && $end !== false && $end > $start ) {
			$decoded = json_decode( substr( $clean, $start, $end - $start + 1 ), true );
			if ( is_array( $decoded ) ) {
				return $decoded;
			}
		}
		return null;
	}
}
