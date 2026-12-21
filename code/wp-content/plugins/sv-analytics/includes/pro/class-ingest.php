<?php
/**
 * Analytics Pro ingest: REST beacon endpoint with token auth, rate limiting,
 * bot filtering, IP anonymization and session upserts.
 *
 * @package Skillzversity\Analytics
 */

namespace Skillzversity\Analytics\Pro;

defined( 'ABSPATH' ) || exit;

final class Ingest {

	const TOKEN_OPTION = 'sv_analytics_pro_token';
	const RATE_LIMIT   = 180; // beacons per minute per anonymized IP.

	const ALLOWED_EVENTS = array(
		'pageview', 'scroll', 'outbound_click', 'file_download', 'cta_click',
		'video_play', 'video_50', 'video_complete', 'site_search',
		'element_click', 'rage_click', 'dead_click',
	);

	public static function init(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	public static function token(): string {
		$token = (string) get_option( self::TOKEN_OPTION, '' );
		if ( '' === $token ) {
			$token = wp_generate_password( 32, false );
			add_option( self::TOKEN_OPTION, $token, '', false );
		}
		return $token;
	}

	public static function routes(): void {
		register_rest_route(
			'sv-analytics/v1',
			'/collect',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'collect' ),
				'permission_callback' => '__return_true', // Token checked in callback (beacons cannot send nonces reliably).
			)
		);
	}

	public static function collect( \WP_REST_Request $request ): \WP_REST_Response {
		$body = json_decode( (string) $request->get_body(), true );
		if ( ! is_array( $body ) ) {
			return new \WP_REST_Response( array( 'ok' => false ), 400 );
		}
		if ( ! hash_equals( self::token(), (string) ( $body['t'] ?? '' ) ) ) {
			return new \WP_REST_Response( array( 'ok' => false ), 403 );
		}
		if ( ! \Skillzversity\Analytics\should_track_first_party() ) {
			return new \WP_REST_Response( array( 'ok' => true, 'skipped' => 'consent' ), 200 );
		}
		if ( '1' === (string) $request->get_header( 'dnt' ) ) {
			return new \WP_REST_Response( array( 'ok' => true, 'skipped' => 'dnt' ), 200 );
		}

		$ua = (string) $request->get_header( 'user-agent' );
		if ( self::is_bot( $ua ) ) {
			return new \WP_REST_Response( array( 'ok' => true, 'skipped' => 'bot' ), 200 );
		}
		if ( self::rate_limited() ) {
			return new \WP_REST_Response( array( 'ok' => false ), 429 );
		}

		$type = sanitize_key( (string) ( $body['e'] ?? '' ) );
		if ( ! in_array( $type, self::ALLOWED_EVENTS, true ) ) {
			return new \WP_REST_Response( array( 'ok' => false ), 400 );
		}

		$session_id = preg_replace( '/[^a-zA-Z0-9\-]/', '', (string) ( $body['sid'] ?? '' ) );
		$visitor_id = preg_replace( '/[^a-zA-Z0-9\-]/', '', (string) ( $body['vid'] ?? '' ) );
		if ( strlen( $session_id ) < 8 || strlen( $session_id ) > 64 ) {
			return new \WP_REST_Response( array( 'ok' => false ), 400 );
		}

		$props_in = isset( $body['p'] ) && is_array( $body['p'] ) ? $body['p'] : array();
		$props    = array();
		foreach ( array( 'ptype', 'label', 'href', 'file', 'depth', 'term', 'video', 'sw', 'sh', 'el', 'text' ) as $k ) {
			if ( isset( $props_in[ $k ] ) ) {
				$props[ $k ] = is_numeric( $props_in[ $k ] ) ? $props_in[ $k ] + 0 : substr( sanitize_text_field( (string) $props_in[ $k ] ), 0, 300 );
			}
		}
		if ( isset( $props_in['oid'] ) ) {
			$props['oid'] = absint( $props_in['oid'] );
		}
		foreach ( array( 'x', 'y' ) as $k ) {
			if ( isset( $props_in[ $k ] ) ) {
				$props[ $k ] = max( 0, min( 1000, absint( $props_in[ $k ] ) ) );
			}
		}

		$ua_parsed = self::parse_ua( $ua );
		$geo       = Geo::locate();
		$event     = array(
			'session_id'   => $session_id,
			'visitor_id'   => substr( $visitor_id, 0, 64 ),
			'user_id'      => get_current_user_id() ?: null,
			'event_type'   => $type,
			'page_url'     => esc_url_raw( substr( (string) ( $body['url'] ?? '' ), 0, 512 ) ),
			'page_title'   => substr( sanitize_text_field( (string) ( $body['title'] ?? '' ) ), 0, 255 ),
			'referrer'     => esc_url_raw( substr( (string) ( $body['ref'] ?? '' ), 0, 512 ) ),
			'utm_source'   => substr( sanitize_text_field( (string) ( $body['us'] ?? '' ) ), 0, 100 ),
			'utm_medium'   => substr( sanitize_text_field( (string) ( $body['um'] ?? '' ) ), 0, 100 ),
			'utm_campaign' => substr( sanitize_text_field( (string) ( $body['uc'] ?? '' ) ), 0, 150 ),
			'device'       => $ua_parsed['device'],
			'browser'      => $ua_parsed['browser'],
			'os'           => $ua_parsed['os'],
			'country'      => $geo['country'],
			'region'       => $geo['region'],
			'city'         => $geo['city'],
			'props'        => $props,
		);

		Schema::insert_event( $event );
		self::upsert_session( $event, 'pageview' === $type );

		// Derived funnel events from page context.
		if ( 'pageview' === $type && 'sv_course' === ( $props['ptype'] ?? '' ) && ! empty( $props['oid'] ) ) {
			$derived               = $event;
			$derived['event_type'] = 'course_view';
			$derived['props']      = array( 'course_id' => (int) $props['oid'] );
			Schema::insert_event( $derived );
			self::upsert_session( $derived, false );
		}
		if ( 'pageview' === $type && 'checkout' === ( $props['ptype'] ?? '' ) ) {
			$derived               = $event;
			$derived['event_type'] = 'checkout_start';
			$derived['props']      = array();
			Schema::insert_event( $derived );
			self::upsert_session( $derived, false );
		}

		return new \WP_REST_Response( array( 'ok' => true ), 200 );
	}

	private static function upsert_session( array $e, bool $is_pageview ): void {
		global $wpdb;
		$table = Schema::sessions_table();
		$now   = current_time( 'mysql' );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is internal.
		$existing = $wpdb->get_row( $wpdb->prepare( "SELECT session_id, utm_source FROM {$table} WHERE session_id = %s", $e['session_id'] ) );
		if ( $existing ) {
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$table} SET last_seen = %s, pageviews = pageviews + %d, events = events + 1, exit_url = %s, user_id = COALESCE(%d, user_id), utm_source = IF(utm_source = '', %s, utm_source), utm_medium = IF(utm_medium = '', %s, utm_medium), utm_campaign = IF(utm_campaign = '', %s, utm_campaign) WHERE session_id = %s",
					$now,
					$is_pageview ? 1 : 0,
					$e['page_url'],
					$e['user_id'],
					$e['utm_source'],
					$e['utm_medium'],
					$e['utm_campaign'],
					$e['session_id']
				)
			);
		} else {
			$wpdb->insert(
				$table,
				array(
					'session_id'   => $e['session_id'],
					'visitor_id'   => $e['visitor_id'],
					'user_id'      => $e['user_id'],
					'first_seen'   => $now,
					'last_seen'    => $now,
					'pageviews'    => $is_pageview ? 1 : 0,
					'events'       => 1,
					'entry_url'    => $e['page_url'],
					'exit_url'     => $e['page_url'],
					'utm_source'   => $e['utm_source'],
					'utm_medium'   => $e['utm_medium'],
					'utm_campaign' => $e['utm_campaign'],
					'device'       => $e['device'],
					'country'      => $e['country'],
					'region'       => $e['region'] ?? '',
					'city'         => $e['city'] ?? '',
				),
				array( '%s', '%s', '%d', '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
			);
		}
		// phpcs:enable
	}

	private static function rate_limited(): bool {
		$key   = 'svap_rl_' . md5( self::anonymized_ip() );
		$count = (int) get_transient( $key );
		if ( $count >= self::RATE_LIMIT ) {
			return true;
		}
		set_transient( $key, $count + 1, MINUTE_IN_SECONDS );
		return false;
	}

	/** Anonymized client IP (last IPv4 octet zeroed; IPv6 truncated). Never stored raw. */
	public static function anonymized_ip(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			$parts    = explode( '.', $ip );
			$parts[3] = '0';
			return implode( '.', $parts );
		}
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			$parts = explode( ':', $ip );
			return implode( ':', array_slice( $parts, 0, 3 ) ) . '::';
		}
		return '0.0.0.0';
	}

	private static function is_bot( string $ua ): bool {
		if ( '' === trim( $ua ) ) {
			return true;
		}
		return (bool) preg_match( '/bot|crawl|spider|slurp|bingpreview|facebookexternalhit|headless|phantom|selenium|puppeteer|lighthouse|pingdom|uptimerobot|semrush|ahrefs|mj12|dotbot|petalbot|yandex|baidu|duckduck|applebot|amazonbot|gptbot|claudebot|ccbot|scrapy|python|curl\/|wget|httpclient|go-http|java\/|libwww|okhttp/i', $ua );
	}

	/** @return array{device:string,browser:string,os:string} */
	private static function parse_ua( string $ua ): array {
		$device = 'desktop';
		if ( preg_match( '/ipad|tablet|kindle|silk/i', $ua ) ) {
			$device = 'tablet';
		} elseif ( preg_match( '/mobi|iphone|android.*mobile|windows phone/i', $ua ) ) {
			$device = 'mobile';
		} elseif ( preg_match( '/android/i', $ua ) ) {
			$device = 'tablet';
		}

		$browser = 'Other';
		if ( preg_match( '/edg\//i', $ua ) ) {
			$browser = 'Edge';
		} elseif ( preg_match( '/opr\/|opera/i', $ua ) ) {
			$browser = 'Opera';
		} elseif ( preg_match( '/chrome\/|crios\//i', $ua ) ) {
			$browser = 'Chrome';
		} elseif ( preg_match( '/firefox\/|fxios\//i', $ua ) ) {
			$browser = 'Firefox';
		} elseif ( preg_match( '/safari\//i', $ua ) ) {
			$browser = 'Safari';
		}

		$os = 'Other';
		if ( preg_match( '/windows/i', $ua ) ) {
			$os = 'Windows';
		} elseif ( preg_match( '/iphone|ipad|ipod/i', $ua ) ) {
			$os = 'iOS';
		} elseif ( preg_match( '/mac os x|macintosh/i', $ua ) ) {
			$os = 'macOS';
		} elseif ( preg_match( '/android/i', $ua ) ) {
			$os = 'Android';
		} elseif ( preg_match( '/linux/i', $ua ) ) {
			$os = 'Linux';
		}

		return array( 'device' => $device, 'browser' => $browser, 'os' => $os );
	}
}
