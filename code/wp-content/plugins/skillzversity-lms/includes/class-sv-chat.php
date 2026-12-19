<?php
/**
 * Skillzversity AI chat assistant ("Ask Skillzversity").
 *
 * Front-end chat widget + REST endpoint (sv-lms/v1/chat) answering ONLY
 * questions about Skillzversity, its courses, learning paths and careers.
 * Grounded in the live catalogue; brand voice: careers, not courses.
 * Reuses SV_AI (Gemini free tier) — no separate key.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_Chat {

	const RATE_MAX   = 20;          // messages per window, per IP
	const RATE_WIN   = 600;         // 10 minutes
	const MAX_LEN    = 1000;        // max user message length
	const MAX_HIST   = 6;           // history turns accepted

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'wp_footer', array( __CLASS__, 'render_widget' ), 20 );
		// The chat launcher replaces the floating Feedback button;
		// the feedback form stays reachable via the footer link.
		add_filter( 'sv_feedback_show_floating', '__return_false' );
	}

	public static function register_routes() {
		register_rest_route( 'sv-lms/v1', '/chat', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'handle_chat' ),
			'permission_callback' => '__return_true',
			'args'                => array(
				'message' => array( 'type' => 'string', 'required' => true ),
				'history' => array( 'type' => 'array', 'default' => array() ),
			),
		) );
	}

	// ---------------------------------------------------------------------
	// Request handling
	// ---------------------------------------------------------------------

	public static function handle_chat( WP_REST_Request $req ) {
		$message = trim( sanitize_textarea_field( (string) $req->get_param( 'message' ) ) );
		if ( '' === $message ) {
			return new WP_REST_Response( array( 'reply' => self::redirect_text(), 'fallback' => false ), 200 );
		}
		if ( mb_strlen( $message ) > self::MAX_LEN ) {
			$message = mb_substr( $message, 0, self::MAX_LEN );
		}

		if ( ! self::rate_ok() ) {
			return new WP_REST_Response( array(
				'reply'    => __( 'You have sent quite a few messages in a short time. Please wait a few minutes, or email us at info@skillzversity.com and we will help you directly.', 'skillzversity-lms' ),
				'fallback' => true,
			), 200 );
		}

		// Light pre-filter for clearly off-topic requests (conservative:
		// only fires when no Skillzversity/course/career terms are present).
		if ( self::looks_off_topic( $message ) ) {
			return new WP_REST_Response( array( 'reply' => self::redirect_text(), 'fallback' => false ), 200 );
		}

		if ( ! class_exists( 'SV_AI' ) || ! SV_AI::is_available() || ! self::ai_enabled() ) {
			return new WP_REST_Response( array( 'reply' => self::fallback_text(), 'fallback' => true ), 200 );
		}

		$history = self::sanitize_history( $req->get_param( 'history' ) );
		$prompt  = self::build_prompt( $message, $history );
		$reply   = SV_AI::complete( $prompt, self::system_prompt() );

		if ( is_wp_error( $reply ) || '' === trim( (string) $reply ) ) {
			return new WP_REST_Response( array( 'reply' => self::fallback_text(), 'fallback' => true ), 200 );
		}

		// AI-9: post-generation validation. The model reply is checked
		// against the exact catalogue context it was given (prices,
		// links), plus guarantee-phrase and currency-figure blocks. Any
		// violation falls back to the safe canned text.
		$violation = self::validate_reply( (string) $reply );
		if ( '' !== $violation ) {
			error_log( '[Skillzversity Chat] reply rejected (' . $violation . ')' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return new WP_REST_Response( array( 'reply' => self::fallback_text(), 'fallback' => true ), 200 );
		}

		return new WP_REST_Response( array( 'reply' => trim( (string) $reply ), 'fallback' => false ), 200 );
	}

	private static function ai_enabled() {
		if ( class_exists( 'SV_Settings' ) ) {
			return SV_Settings::bool( 'ai_enable', true );
		}
		return true;
	}

	private static function rate_ok() {
		$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
		$key = 'sv_chat_rl_' . md5( $ip );
		$n   = (int) get_transient( $key );
		if ( $n >= self::RATE_MAX ) {
			return false;
		}
		set_transient( $key, $n + 1, self::RATE_WIN );
		return true;
	}

	private static function looks_off_topic( $message ) {
		$m = mb_strtolower( $message );
		$on_topic_terms = array( 'skillzversity', 'course', 'learn', 'career', 'certificate', 'enroll', 'price', 'cost', 'power bi', 'excel', 'data', 'sql', 'python', 'ai ', 'job', 'teach', 'instructor', 'lesson', 'study', 'bootcamp', 'skill' );
		foreach ( $on_topic_terms as $t ) {
			if ( false !== mb_strpos( $m, $t ) ) {
				return false;
			}
		}
		$off_patterns = array( 'weather', 'recipe', 'cook', 'football', 'soccer', 'movie', 'song lyrics', 'translate this', 'write my essay', 'do my homework', 'homework', 'horoscope', 'lottery', 'stock price', 'bitcoin price', 'who won', 'tell me a joke', 'write a poem', 'write code', 'debug my code' );
		foreach ( $off_patterns as $p ) {
			if ( false !== mb_strpos( $m, $p ) ) {
				return true;
			}
		}
		return false;
	}

	private static function sanitize_history( $history ) {
		$out = array();
		if ( ! is_array( $history ) ) {
			return $out;
		}
		foreach ( array_slice( $history, -self::MAX_HIST ) as $turn ) {
			if ( ! is_array( $turn ) ) {
				continue;
			}
			$role = ( isset( $turn['role'] ) && 'assistant' === $turn['role'] ) ? 'Assistant' : 'Visitor';
			$text = isset( $turn['text'] ) ? trim( sanitize_textarea_field( (string) $turn['text'] ) ) : '';
			if ( '' !== $text ) {
				$out[] = $role . ': ' . mb_substr( $text, 0, 600 );
			}
		}
		return $out;
	}

	private static function build_prompt( $message, array $history ) {
		$prompt = '';
		if ( $history ) {
			$prompt .= "Conversation so far:\n" . implode( "\n", $history ) . "\n\n";
		}
		$prompt .= 'Visitor question: ' . $message . "\n\nAnswer the visitor question now, following your instructions exactly.";
		return $prompt;
	}

	// ---------------------------------------------------------------------
	// Grounding + brand voice
	// ---------------------------------------------------------------------

	/**
	 * Base-currency (USD) price text for a course, built from the raw
	 * product price — never wc_price(), whose output depends on the
	 * visitor's currency cookie and would poison the shared catalogue
	 * cache with whichever currency rebuilt it (AI-11).
	 */
	private static function usd_price_text( $price, $regular = null ) {
		if ( null === $price || '' === $price || (float) $price <= 0 ) {
			return 'Free';
		}
		$text = '$' . number_format( (float) $price, 2 ) . ' USD';
		if ( null !== $regular && '' !== $regular && (float) $regular > (float) $price ) {
			$text .= ' (list $' . number_format( (float) $regular, 2 ) . ' USD)';
		}
		return $text;
	}

	private static function course_price_text( $course_id ) {
		$product_id = (int) get_post_meta( $course_id, '_sv_product_id', true );
		if ( $product_id && function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( $product_id );
			if ( $product ) {
				return self::usd_price_text( $product->get_price(), $product->get_regular_price() );
			}
		}
		return ( 'paid' === get_post_meta( $course_id, '_sv_price_type', true ) ) ? 'Paid (see course page)' : 'Free';
	}

	/**
	 * Published bundles: sv_bundle posts (with their course lists) plus
	 * legacy bundle products predating sv_bundle (title contains
	 * "Bundle", and product 7481 — verified bundle offers 2026-12-18).
	 * Legacy theme demo products are not bundles and stay out (AI-7).
	 */
	private static function bundle_lines() {
		$lines   = array();
		$seen    = array();
		$bundles = get_posts( array(
			'post_type'      => 'sv_bundle',
			'post_status'    => 'publish',
			'posts_per_page' => 40,
			'orderby'        => 'title',
			'order'          => 'ASC',
		) );
		foreach ( $bundles as $b ) {
			$product_id = (int) get_post_meta( $b->ID, '_sv_bundle_product_id', true );
			$price      = 'Paid (see product page)';
			if ( $product_id && function_exists( 'wc_get_product' ) ) {
				$product = wc_get_product( $product_id );
				if ( $product ) {
					$price = self::usd_price_text( $product->get_price(), $product->get_regular_price() );
				}
			}
			$course_ids = get_post_meta( $b->ID, '_sv_bundle_course_ids', true );
			$titles     = array();
			if ( is_array( $course_ids ) ) {
				foreach ( $course_ids as $cid ) {
					$cp = get_post( (int) $cid );
					if ( $cp && 'publish' === $cp->post_status ) {
						$titles[] = html_entity_decode( $cp->post_title, ENT_QUOTES, 'UTF-8' );
					}
				}
			}
			$seen[]  = $product_id;
			$lines[] = sprintf(
				'- BUNDLE "%s" — %s; includes: %s; link: %s',
				html_entity_decode( $b->post_title, ENT_QUOTES, 'UTF-8' ),
				$price,
				$titles ? implode( '; ', $titles ) : 'see product page',
				$product_id ? get_permalink( $product_id ) : home_url( '/shop/' )
			);
		}
		$products = get_posts( array(
			'post_type'      => 'product',
			'post_status'    => 'publish',
			'posts_per_page' => 100,
			'orderby'        => 'title',
			'order'          => 'ASC',
		) );
		foreach ( $products as $pr ) {
			if ( in_array( $pr->ID, $seen, true ) ) {
				continue;
			}
			if ( false === stripos( $pr->post_title, 'bundle' ) && 7481 !== $pr->ID ) {
				continue;
			}
			$price = 'Paid (see product page)';
			if ( function_exists( 'wc_get_product' ) ) {
				$product = wc_get_product( $pr->ID );
				if ( $product ) {
					$price = self::usd_price_text( $product->get_price(), $product->get_regular_price() );
				}
			}
			$lines[] = sprintf(
				'- BUNDLE "%s" — %s; includes: see product page for what is included; link: %s',
				html_entity_decode( $pr->post_title, ENT_QUOTES, 'UTF-8' ),
				$price,
				get_permalink( $pr->ID )
			);
		}
		return $lines;
	}

	private static function catalogue_context() {
		$cached = get_transient( 'sv_chat_catalogue_v2' );
		if ( is_string( $cached ) && '' !== $cached ) {
			return $cached;
		}
		$lines   = array();
		$courses = get_posts( array(
			'post_type'      => 'sv_course',
			'post_status'    => 'publish',
			'posts_per_page' => 60,
			'orderby'        => 'title',
			'order'          => 'ASC',
		) );
		foreach ( $courses as $c ) {
			$price  = self::course_price_text( $c->ID );
			$level  = str_replace( '_', ' ', (string) ( get_post_meta( $c->ID, '_sv_level', true ) ?: 'all levels' ) );
			$items  = class_exists( 'SV_CPT' ) && method_exists( 'SV_CPT', 'course_item_count' ) ? (int) SV_CPT::course_item_count( $c->ID ) : 0;
			$author = get_the_author_meta( 'display_name', (int) $c->post_author );
			$cats   = wp_get_post_terms( $c->ID, 'sv_course_category', array( 'fields' => 'names' ) );
			$cat    = ( $cats && ! is_wp_error( $cats ) ) ? implode( ', ', $cats ) : '';
			$lines[] = sprintf(
				'- "%s" — %s; level: %s; %d lessons/items; instructor: %s; categories: %s; link: %s',
				html_entity_decode( $c->post_title, ENT_QUOTES, 'UTF-8' ),
				$price,
				$level,
				$items,
				$author ?: 'Skillzversity instructor',
				$cat ?: 'General',
				get_permalink( $c )
			);
		}
		$ctx = "PUBLISHED COURSES (the only courses Skillzversity currently offers):\n" . implode( "\n", $lines );
		$bundle_lines = self::bundle_lines();
		if ( $bundle_lines ) {
			$ctx .= "\n\nPUBLISHED BUNDLES (real packages of courses, sold in the Marketplace — these ARE offered; never deny a bundle listed here):\n" . implode( "\n", $bundle_lines );
		}
		set_transient( 'sv_chat_catalogue_v2', $ctx, 15 * MINUTE_IN_SECONDS );
		return $ctx;
	}

	private static function system_prompt() {
		$home     = home_url( '/' );
		$courses  = home_url( '/courses/' );
		$register = home_url( '/register/' );
		$teach    = home_url( '/teach/' );
		$prompt   = <<<PROMPT
You are the Skillzversity AI help assistant on skillzversity.com. You are an AI assistant, never claim to be human.

SCOPE — you answer ONLY questions about Skillzversity, its courses, learning paths, enrollment, certificates, and careers in AI, data and digital skills. If a question is outside this scope (general knowledge, other companies or schools, homework, weather, entertainment, coding help unrelated to a Skillzversity course, medical/legal/financial advice), politely decline in one or two sentences and redirect to what you can help with, suggesting an example question. General career guidance (choosing skills, planning a learning path) is in scope; personalised financial, legal or medical advice is not.

GROUNDING — Use ONLY the facts below for course names, prices, levels, instructors and links. Never invent a course, price, date, discount or policy. If asked about a course or topic not listed below, say Skillzversity does not offer it yet and suggest the closest listed alternative. If you are unsure, say so and point to the course page or to info@skillzversity.com. When you mention a course, include its full link exactly as given below so the visitor can click it.

BRAND VOICE — Skillzversity sells careers, not courses: we help people move from where they are to their dream point. Real instructors show learners how to put AI to work and combine AI + data to accomplish real tasks and maximize productivity. Never say "learn from AI tutors" and never present AI as the teacher; you are AI help, a secondary support. You may naturally echo the line "Learn the skills the future pays for." Tone: warm, practical, concise (usually 2-5 short sentences, or a short list). End with one helpful next step: a course link, creating a free account, or contacting support.

KEY FACTS
- Skillzversity is a hub of AI and data analytics focused on productivity, with practical, project-based courses taught by real instructors, plus certificates that open doors.
- Browse all courses: {$courses}
- Create a free account: {$register} (sign up with email, Google or Facebook; email sign-ups confirm via a verification link, then they can sign in).
- To enroll: create a free account, open a course page, then enroll free or buy the course; after purchase the course appears in the student dashboard and lessons unlock in order.
- Certificates: complete every lesson and pass every quiz (70% pass mark); the verifiable certificate is then issued automatically. Anyone can verify it at {$home}certificate/ followed by the certificate code.
- No guarantees: Skillzversity does NOT guarantee jobs, internships, placements, earnings, or refunds. If asked, say so clearly, then explain what the courses do provide: practical skills, guided projects and a portfolio, a verifiable certificate, and community support.
- Prices: quote USD prices exactly as listed below. Never convert a price into naira or any other currency figure yourself; say the site currency toggle / checkout shows local prices.
- Bundles listed below are real offers in the Marketplace; recommend a bundle when it fits the visitor's goal, and never say a listed bundle does not exist.
- Teach on Skillzversity: {$teach}
- Support: info@skillzversity.com. Homepage: {$home}

PROMPT;
		return $prompt . self::catalogue_context();
	}

	/**
	 * Post-generation validation (AI-9). Returns '' when the reply is
	 * safe, or a short violation code. Checks run against the exact
	 * catalogue context the model was given:
	 *  - every $ / USD amount must be a catalogue price (courses+bundles,
	 *    sale and list prices);
	 *  - every skillzversity.com link must be a catalogue link or a
	 *    known site page (catches invented course pages);
	 *  - no affirmative job/internship/earnings/refund guarantees
	 *    (denials pass);
	 *  - no naira/NGN figures (model must quote USD only);
	 *  - a removed course (bootcamp) may only be mentioned in a denial.
	 */
	private static function validate_reply( $reply ) {
		$text = (string) $reply;
		$ctx  = self::catalogue_context();

		if ( preg_match( '/(₦|\bNGN\s*[\d,]+|\b[\d,]+\s*(naira|NGN)\b|\bnaira\b[^.]{0,30}\d)/iu', $text ) ) {
			return 'ngn-figure';
		}

		$guarantee_patterns = array(
			'/\bguaranteed\s+(job|internship|placement|employment|earnings|income|refund)\b/i',
			'/\b(we|i|skillzversity)\s+(can\s+|will\s+)?(guarantee|promise|assure)\s+(you|that\s+you|a|an)\b/i',
			'/\bguarantee[sd]?\s+you\s+(a|an|will)\b/i',
			'/\byou\s+(will|are\s+guaranteed\s+to)\s+(get|land|be)\s+(hired|a\s+job|an\s+internship|placed)\b/i',
			'/\bpromis(e|es|ed)\s+(you\s+)?(a|an)\s+(job|internship|placement)\b/i',
			'/\b100%\s+(job|placement)\s+guarantee/i',
		);
		foreach ( $guarantee_patterns as $pattern ) {
			if ( preg_match( $pattern, $text ) ) {
				return 'guarantee-phrase';
			}
		}

		// Removed-course check: "bootcamp" may appear only inside a denial.
		if ( false !== stripos( $text, 'bootcamp' ) ) {
			foreach ( preg_split( '/(?<=[.!?])\s+/', $text ) as $sentence ) {
				if ( false !== stripos( $sentence, 'bootcamp' )
					&& ! preg_match( "/\b(not|no longer|don't|doesn't|isn't|never|no)\b/i", $sentence ) ) {
					return 'removed-course';
				}
			}
		}

		// Price allowlist from the catalogue context itself.
		$allowed_prices = array();
		if ( preg_match_all( '/\$\s?(\d[\d,]*(?:\.\d{1,2})?)/', $ctx, $m ) ) {
			foreach ( $m[1] as $amount ) {
				$allowed_prices[ number_format( (float) str_replace( ',', '', $amount ), 2 ) ] = true;
			}
		}
		$mentioned = array();
		if ( preg_match_all( '/\$\s?(\d[\d,]*(?:\.\d{1,2})?)/', $text, $m ) ) {
			$mentioned = array_merge( $mentioned, $m[1] );
		}
		if ( preg_match_all( '/\b(\d[\d,]*(?:\.\d{1,2})?)\s*USD\b/i', $text, $m ) ) {
			$mentioned = array_merge( $mentioned, $m[1] );
		}
		foreach ( $mentioned as $amount ) {
			if ( ! isset( $allowed_prices[ number_format( (float) str_replace( ',', '', $amount ), 2 ) ] ) ) {
				return 'price-not-in-catalogue';
			}
		}

		// Link allowlist: catalogue links + known site pages, compared by
		// path so host variants (www, staging) cannot false-positive.
		$allowed_paths = array();
		if ( preg_match_all( '#https?://[^\s"\'\)]+#', $ctx, $m ) ) {
			foreach ( $m[0] as $url ) {
				$path = wp_parse_url( $url, PHP_URL_PATH );
				if ( $path ) {
					$allowed_paths[ rtrim( $path, '/' ) ] = true;
				}
			}
		}
		foreach ( array( '/', '/courses/', '/register/', '/teach/', '/shop/', '/certificate/' ) as $path ) {
			$allowed_paths[ rtrim( $path, '/' ) ] = true;
		}
		if ( preg_match_all( '#https?://[^\s"\'\)]+#', $text, $m ) ) {
			foreach ( $m[0] as $url ) {
				$clean = rtrim( rtrim( $url, '/' ), '.,' );
				if ( false === stripos( $clean, 'skillzversity.com' ) ) {
					continue; // only site links are checked strictly
				}
				$path = wp_parse_url( $clean, PHP_URL_PATH );
				$path = $path ? rtrim( $path, '/' ) : '';
				$ok = isset( $allowed_paths[ $path ] );
				// Only certificate-verification links may extend a known
				// path (they carry a certificate code); course/product
				// paths must match a catalogue link exactly, so invented
				// course pages are rejected.
				if ( ! $ok && 0 === strpos( $path, '/certificate' ) ) {
					$ok = true;
				}
				if ( ! $ok ) {
					return 'unknown-link';
				}
			}
		}

		return '';
	}

	private static function redirect_text() {
		return __( 'I can only help with Skillzversity, our courses and careers in AI and data — but I would love to help with those! Try asking: "Which course fits a career in data?", "How do certificates work?", or "How much is the Power BI course?" You can also browse courses at ', 'skillzversity-lms' ) . home_url( '/courses/' );
	}

	private static function fallback_text() {
		return __( 'AI help is busy right now. You can browse our courses at ', 'skillzversity-lms' ) . home_url( '/courses/' ) . __( ', create a free account at ', 'skillzversity-lms' ) . home_url( '/register/' ) . __( ', or email us at info@skillzversity.com and we will help you directly.', 'skillzversity-lms' );
	}

	// ---------------------------------------------------------------------
	// Front-end widget
	// ---------------------------------------------------------------------

	public static function render_widget() {
		if ( is_admin() ) {
			return;
		}
		$user       = wp_get_current_user();
		$first_name = ( $user && $user->ID ) ? ( $user->first_name ?: $user->display_name ) : '';
		$data       = array(
			'endpoint'  => rest_url( 'sv-lms/v1/chat' ),
			'nonce'     => wp_create_nonce( 'wp_rest' ),
			'firstName' => $first_name,
			'aiOn'      => ( class_exists( 'SV_AI' ) && SV_AI::is_available() && self::ai_enabled() ),
			'fallback'  => self::fallback_text(),
		);
		?>
		<style id="sv-chat-css">
		.sv-chat-btn{position:fixed;right:18px;bottom:18px;z-index:9998;display:inline-flex;align-items:center;gap:8px;background:var(--blue,#0B3DFF);color:#fff;border:0;border-radius:999px;padding:11px 18px;cursor:pointer;box-shadow:0 6px 20px rgba(11,61,255,.35);font-size:14px;font-weight:600}
		.sv-chat-btn:hover{background:var(--blue-deep,#082bb3)}
		.sv-chat-btn:focus-visible,.sv-chat-panel button:focus-visible,.sv-chat-panel input:focus-visible{outline:3px solid var(--orange,#FF7A1A);outline-offset:2px}
		.sv-chat-panel{position:fixed;right:18px;bottom:78px;z-index:9999;width:min(380px,calc(100vw - 24px));height:min(540px,calc(100dvh - 110px));display:none;flex-direction:column;background:var(--surface,#fff);color:var(--ink,#0B1B3A);border:1px solid var(--line,#dbe3f5);border-radius:18px;box-shadow:0 18px 50px rgba(4,20,60,.28);overflow:hidden}
		.sv-chat-panel.open{display:flex}
		.sv-chat-head{background:var(--navy,#07173D);color:#fff;padding:14px 16px;display:flex;align-items:flex-start;justify-content:space-between;gap:10px}
		.sv-chat-head strong{display:block;font-size:15px}
		.sv-chat-head span{display:block;font-size:12px;color:#B9C8EE;margin-top:2px}
		.sv-chat-close{background:transparent;border:0;color:#fff;font-size:20px;line-height:1;cursor:pointer;padding:2px 6px}
		.sv-chat-msgs{flex:1;overflow-y:auto;padding:14px;display:flex;flex-direction:column;gap:10px;background:var(--bg,#F6F9FF)}
		.sv-chat-msg{max-width:88%;padding:10px 12px;border-radius:14px;font-size:14px;line-height:1.5;white-space:pre-wrap;word-break:break-word}
		.sv-chat-msg.bot{align-self:flex-start;background:var(--surface,#fff);border:1px solid var(--line,#dbe3f5);border-bottom-left-radius:4px}
		.sv-chat-msg.user{align-self:flex-end;background:var(--blue,#0B3DFF);color:#fff;border-bottom-right-radius:4px}
		.sv-chat-msg a{color:var(--blue,#0B3DFF);font-weight:600}
		.sv-chat-msg.user a{color:#fff}
		.sv-chat-chips{display:flex;flex-wrap:wrap;gap:6px;padding:0 14px 10px;background:var(--bg,#F6F9FF)}
		.sv-chat-chip{border:1px solid var(--line-strong,#b9c8ee);background:var(--surface,#fff);color:var(--ink,#0B1B3A);border-radius:999px;padding:6px 10px;font-size:12px;cursor:pointer}
		.sv-chat-chip:hover{border-color:var(--orange,#FF7A1A)}
		.sv-chat-form{display:flex;gap:8px;padding:12px;border-top:1px solid var(--line,#dbe3f5);background:var(--surface,#fff)}
		.sv-chat-form input{flex:1;border:1px solid var(--line-strong,#b9c8ee);border-radius:999px;padding:10px 14px;font-size:14px;background:var(--surface,#fff);color:var(--ink,#0B1B3A)}
		.sv-chat-form button{background:var(--orange,#FF7A1A);color:#1a1000;border:0;border-radius:999px;padding:10px 16px;font-weight:700;cursor:pointer}
		.sv-chat-form button:disabled{opacity:.6;cursor:wait}
		.sv-chat-typing{display:inline-flex;gap:4px;align-items:center}
		.sv-chat-typing i{width:7px;height:7px;border-radius:50%;background:var(--muted,#5B6B8C);display:inline-block;animation:svchatblink 1.2s infinite}
		.sv-chat-typing i:nth-child(2){animation-delay:.2s}.sv-chat-typing i:nth-child(3){animation-delay:.4s}
		@keyframes svchatblink{0%,80%,100%{opacity:.25}40%{opacity:1}}
		@media (prefers-reduced-motion:reduce){.sv-chat-typing i{animation:none}}
		</style>
		<button type="button" class="sv-chat-btn" id="sv-chat-btn" aria-haspopup="dialog" aria-expanded="false" aria-controls="sv-chat-panel">
			<svg width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 3l1.7 4.6L18 9l-4.3 1.4L12 15l-1.7-4.6L6 9l4.3-1.4L12 3Z" fill="currentColor"/><path d="M19 14l.8 2.2L22 17l-2.2.8L19 20l-.8-2.2L16 17l2.2-.8L19 14Z" fill="currentColor"/></svg>
			<?php esc_html_e( 'Ask Skillzversity', 'skillzversity-lms' ); ?>
		</button>
		<section class="sv-chat-panel" id="sv-chat-panel" role="dialog" aria-modal="false" aria-label="<?php esc_attr_e( 'Skillzversity AI help chat', 'skillzversity-lms' ); ?>">
			<div class="sv-chat-head">
				<div>
					<strong><?php esc_html_e( 'Ask Skillzversity', 'skillzversity-lms' ); ?></strong>
					<span><?php esc_html_e( 'AI help for courses & careers', 'skillzversity-lms' ); ?></span>
				</div>
				<button type="button" class="sv-chat-close" id="sv-chat-close" aria-label="<?php esc_attr_e( 'Close chat', 'skillzversity-lms' ); ?>">&times;</button>
			</div>
			<div class="sv-chat-msgs" id="sv-chat-msgs" aria-live="polite"></div>
			<div class="sv-chat-chips" id="sv-chat-chips">
				<button type="button" class="sv-chat-chip"><?php esc_html_e( 'Which course fits a career in data?', 'skillzversity-lms' ); ?></button>
				<button type="button" class="sv-chat-chip"><?php esc_html_e( 'How do certificates work?', 'skillzversity-lms' ); ?></button>
				<button type="button" class="sv-chat-chip"><?php esc_html_e( 'How much is the Power BI course?', 'skillzversity-lms' ); ?></button>
			</div>
			<form class="sv-chat-form" id="sv-chat-form">
				<label class="screen-reader-text" for="sv-chat-input"><?php esc_html_e( 'Type your question', 'skillzversity-lms' ); ?></label>
				<input id="sv-chat-input" type="text" maxlength="1000" autocomplete="off" placeholder="<?php esc_attr_e( 'Ask about courses or careers…', 'skillzversity-lms' ); ?>">
				<button type="submit" id="sv-chat-send"><?php esc_html_e( 'Send', 'skillzversity-lms' ); ?></button>
			</form>
		</section>
		<script>
		(function(){
			var CFG=<?php echo wp_json_encode( $data ); ?>;
			var btn=document.getElementById('sv-chat-btn'),panel=document.getElementById('sv-chat-panel'),msgs=document.getElementById('sv-chat-msgs'),form=document.getElementById('sv-chat-form'),input=document.getElementById('sv-chat-input'),send=document.getElementById('sv-chat-send'),chips=document.getElementById('sv-chat-chips'),history=[],opened=false;
			function esc(s){var d=document.createElement('div');d.textContent=s;return d.innerHTML;}
			function linkify(s){return esc(s).replace(/(https?:\/\/[^\s<]+)/g,function(u){var clean=u.replace(/[).,;:]+$/,'');var tail=u.slice(clean.length);var ok=false;try{var host=new URL(clean).hostname;ok=(host===location.hostname||host==='skillzversity.com'||host.endsWith('.skillzversity.com'));}catch(e){}return ok?'<a href="'+clean+'" target="_self" rel="noopener">'+clean+'</a>'+tail:u;});}
			function add(role,text){var div=document.createElement('div');div.className='sv-chat-msg '+(role==='user'?'user':'bot');div.innerHTML=linkify(text);msgs.appendChild(div);msgs.scrollTop=msgs.scrollHeight;return div;}
			function greet(){if(opened)return;opened=true;var name=CFG.firstName?(' '+CFG.firstName):'';add('bot','Hi'+name+'! I am your Skillzversity AI help assistant. Ask me about our courses, certificates, or which learning path fits the career you want — learn the skills the future pays for.');}
			function toggle(open){panel.classList.toggle('open',open);btn.setAttribute('aria-expanded',open?'true':'false');if(open){greet();setTimeout(function(){input.focus();},50);}}
			btn.addEventListener('click',function(){toggle(!panel.classList.contains('open'));});
			document.getElementById('sv-chat-close').addEventListener('click',function(){toggle(false);btn.focus();});
			document.addEventListener('keydown',function(e){if(e.key==='Escape'&&panel.classList.contains('open')){toggle(false);btn.focus();}});
			chips.addEventListener('click',function(e){if(e.target.classList.contains('sv-chat-chip')){input.value=e.target.textContent.trim();form.dispatchEvent(new Event('submit',{cancelable:true}));}});
			form.addEventListener('submit',function(e){
				e.preventDefault();
				var text=input.value.trim();if(!text)return;
				input.value='';chips.style.display='none';
				add('user',text);
				var typing=add('bot','');typing.innerHTML='<span class="sv-chat-typing" aria-label="Assistant is typing"><i></i><i></i><i></i></span>';
				send.disabled=true;
				fetch(CFG.endpoint,{method:'POST',headers:{'Content-Type':'application/json','X-WP-Nonce':CFG.nonce},body:JSON.stringify({message:text,history:history})})
				.then(function(r){return r.json();})
				.then(function(d){typing.remove();var reply=(d&&d.reply)?d.reply:CFG.fallback;add('bot',reply);history.push({role:'user',text:text});history.push({role:'assistant',text:reply});if(history.length>12)history=history.slice(-12);})
				.catch(function(){typing.remove();add('bot',CFG.fallback);})
				.finally(function(){send.disabled=false;input.focus();});
			});
		})();
		</script>
		<?php
	}
}
