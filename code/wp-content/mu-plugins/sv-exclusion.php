<?php
/**
 * Plugin Name: SV Owner and Internal Exclusion
 * Description: Keeps owner, staff and internal QA check visits out of
 *              Skillzversity analytics (GA4, Analytics Pro, Full Traffic).
 *              Browsing is unchanged; only counting stops. Students and
 *              real visitors are counted normally.
 * Version:     1.0.0
 * Author:      Skillzversity
 *
 * How exclusion works:
 *  - Staff roles (administrator, co-admin, shop manager, editor, author,
 *    instructor) are never recorded while signed in.
 *  - Internal QA/test accounts (qa or test as a name segment) are never
 *    recorded while signed in.
 *  - Signing in as staff or QA sets the necessary cookie sv_no_count
 *    (12 months) so later guest browsing on that device is not recorded.
 *  - Internal verification traffic must carry the internal-check marker:
 *    header X-SV-Internal-Check: 1 and query parameter sv_internal=1
 *    (user-agent token SVInternalCheck also honoured). Marked requests
 *    are never recorded and set the exclusion cookie on that device.
 *  - A private registry outside the web root holds one-way hashes of
 *    owner/internal IP addresses for 30 days, refreshed on staff sign-in
 *    or marked requests, so the Full Traffic log parser can skip those
 *    visits. Raw IP addresses are never stored in the registry, the
 *    aggregate tables, or the admin report.
 *  - A signed-in student or customer is always counted, even on a device
 *    or network that carries the exclusion cookie or registry entry.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

final class SV_Exclusion {

	const COOKIE        = 'sv_no_count';
	const COOKIE_DAYS   = 365;
	const REGISTRY_DAYS = 30;
	const REGISTRY_CAP  = 200;
	const STAFF_ROLES   = array( 'administrator', 'sv_co_admin', 'shop_manager', 'editor', 'author', 'tutor_instructor', 'sv_instructor' );

	public static function init(): void {
		add_action( 'init', array( self::class, 'on_request' ), 1 );
		add_action( 'wp_login', array( self::class, 'on_login' ), 10, 2 );
		// Run after the consent gate (priority 999): exclusion always wins.
		add_filter( 'sv_analytics_load', array( self::class, 'gate' ), 1000 );
		add_filter( 'sv_analytics_fp_load', array( self::class, 'gate' ), 1000 );
	}

	public static function gate( $load ) {
		return $load && null === self::current_kind();
	}

	/* ---------------- Detection ---------------- */

	/** internal QA check marker on this request. */
	public static function marker_present(): bool {
		if ( isset( $_SERVER['HTTP_X_SV_INTERNAL_CHECK'] )
			&& '1' === sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_SV_INTERNAL_CHECK'] ) ) ) {
			return true;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only marker.
		if ( isset( $_GET['sv_internal'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['sv_internal'] ) ) ) {
			return true;
		}
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		return self::ua_is_internal( $ua );
	}

	/** Distinctive Internal QA user-agent tokens. */
	public static function ua_is_internal( string $ua ): bool {
		if ( false !== strpos( $ua, 'SVInternalCheck' ) ) {
			return true;
		}
		// QA agents used by internal verification, e.g. SVRB-QA/1.0,
		// Mozilla/5.0 QA-continuity, Mozilla/5.0 (Linux; Android 14) QA.
		return (bool) preg_match( '/\bSV[A-Z]{2}-QA\b|\bQA-(continuity|Audit|Interview)\b|Mozilla\/5\.0 QA\b|\(Linux; Android [0-9]+\) QA\b/', $ua );
	}

	public static function is_qa_user( $user ): bool {
		if ( ! $user || empty( $user->user_login ) ) {
			return false;
		}
		$login = strtolower( (string) $user->user_login );
		$email = strtolower( (string) ( $user->user_email ?? '' ) );
		$local = false !== strpos( $email, '@' ) ? substr( $email, 0, strpos( $email, '@' ) ) : $email;
		$pattern = '/(^|[._-])(qa|test|testing|internal)([._-]|\d|$)/';
		return (bool) ( preg_match( $pattern, $login ) || preg_match( $pattern, $local ) );
	}

	public static function is_staff_user( $user ): bool {
		if ( ! $user || empty( $user->roles ) ) {
			return false;
		}
		return (bool) array_intersect( self::STAFF_ROLES, (array) $user->roles );
	}

	/** Exclusion kind for a user account: owner, internal, or null. */
	public static function user_kind( $user ): ?string {
		if ( self::is_qa_user( $user ) ) {
			return 'internal';
		}
		if ( self::is_staff_user( $user ) ) {
			return 'owner';
		}
		return null;
	}

	private static function cookie_user() {
		if ( ! defined( 'LOGGED_IN_COOKIE' ) || empty( $_COOKIE[ LOGGED_IN_COOKIE ] ) ) {
			return null;
		}
		$value   = sanitize_text_field( wp_unslash( $_COOKIE[ LOGGED_IN_COOKIE ] ) );
		$user_id = wp_validate_auth_cookie( $value, 'logged_in' );
		return $user_id ? get_userdata( $user_id ) : null;
	}

	public static function request_ip(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}

	/**
	 * Exclusion kind for the current request: owner, internal, or null
	 * when the visit should be counted.
	 */
	public static function current_kind(): ?string {
		static $kind = false;
		if ( false !== $kind ) {
			return $kind;
		}
		$kind = null;
		if ( self::marker_present() ) {
			$kind = 'internal';
			return $kind;
		}
		$user = is_user_logged_in() ? wp_get_current_user() : self::cookie_user();
		if ( $user ) {
			// Staff and QA accounts are excluded. A signed-in student or
			// customer is counted even on an excluded device or network.
			// cookie_user covers analytics beacons, where WordPress does
			// not authenticate cookie requests without a nonce; the
			// signed sign-in cookie is validated only to decide counting.
			$kind = self::user_kind( $user );
			return $kind;
		}
		if ( isset( $_COOKIE[ self::COOKIE ] ) ) {
			$value = sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ) );
			if ( 'owner' === $value || 'internal' === $value ) {
				$kind = $value;
				return $kind;
			}
		}
		$ip = self::request_ip();
		if ( '' !== $ip ) {
			$kind = self::registry_kind_for_ip( $ip, time() );
		}
		return $kind;
	}

	/* ---------------- Cookie and registry upkeep ---------------- */

	public static function on_request(): void {
		if ( wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}
		if ( self::marker_present() ) {
			self::register_ip( self::request_ip(), 'internal' );
			self::set_cookie( 'internal' );
			return;
		}
		if ( is_user_logged_in() ) {
			$kind = self::user_kind( wp_get_current_user() );
			if ( null !== $kind ) {
				self::register_ip( self::request_ip(), $kind );
				self::set_cookie( $kind );
			}
		}
	}

	public static function on_login( $user_login, $user ): void {
		$kind = self::user_kind( $user );
		if ( null !== $kind ) {
			self::register_ip( self::request_ip(), $kind );
			self::set_cookie( $kind );
		}
	}

	private static function set_cookie( string $kind ): void {
		if ( headers_sent() ) {
			return;
		}
		$current = isset( $_COOKIE[ self::COOKIE ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) : '';
		if ( $current === $kind ) {
			return;
		}
		setcookie(
			self::COOKIE,
			$kind,
			array(
				'expires'  => time() + self::COOKIE_DAYS * DAY_IN_SECONDS,
				'path'     => '/',
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
		$_COOKIE[ self::COOKIE ] = $kind;
	}

	/* ---------------- Private IP registry (hashes only) ---------------- */

	public static function registry_path(): string {
		// Outside the web root: ABSPATH is the site folder, its parent is
		// the hosting account home, which is not web accessible.
		return dirname( rtrim( ABSPATH, '/' ) ) . '/.sv-exclusion-registry.json';
	}

	public static function ip_hash( string $ip ): string {
		// IPv6 devices rotate the host part of their address, so the
		// registry keys on the /64 network prefix. IPv4 keys on the
		// exact address. Either way only a one-way hash is stored.
		$key = $ip;
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			$packed = inet_pton( $ip );
			if ( false !== $packed ) {
				$key = bin2hex( substr( $packed, 0, 8 ) ) . '/64';
			}
		}
		return hash_hmac( 'sha256', $key, wp_salt( 'auth' ) );
	}

	private static $registry_cache = null;

	/** @return array<string,array{kind:string,expires:int,historical_until:int}> */
	public static function registry_read(): array {
		if ( null !== self::$registry_cache ) {
			return self::$registry_cache;
		}
		self::$registry_cache = array();
		$path = self::registry_path();
		if ( is_readable( $path ) ) {
			$data = json_decode( (string) file_get_contents( $path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- private registry file.
			if ( is_array( $data ) ) {
				self::$registry_cache = $data;
			}
		}
		return self::$registry_cache;
	}

	private static function registry_write( array $registry ): void {
		self::$registry_cache = $registry;
		$path = self::registry_path();
		$tmp  = $path . '.tmp';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- private registry file.
		if ( false !== file_put_contents( $tmp, wp_json_encode( $registry ), LOCK_EX ) ) {
			@chmod( $tmp, 0600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- best effort permissions.
			rename( $tmp, $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- atomic replace.
			@chmod( $path, 0600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- best effort permissions.
		}
	}

	/**
	 * Record an owner/internal IP hash for 30 days. A historical entry
	 * (seeded from December logs) only excludes visits up to its
	 * historical_until time and never excludes future visits until the
	 * address signs in or carries the marker again.
	 */
	public static function register_ip( string $ip, string $kind, int $historical_until = 0 ): void {
		if ( '' === $ip || ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return;
		}
		$now      = time();
		$registry = self::registry_read();
		$hash     = self::ip_hash( $ip );
		$existing = $registry[ $hash ] ?? null;

		if ( $historical_until > 0 ) {
			if ( $existing && (int) ( $existing['historical_until'] ?? 0 ) >= $historical_until ) {
				return;
			}
			$registry[ $hash ] = array(
				'kind'             => 'combined',
				'from'             => 0,
				'expires'          => $existing ? (int) $existing['expires'] : 0,
				'historical_until' => $historical_until,
			);
			self::registry_write( self::registry_prune( $registry, $now ) );
			return;
		}

		// Throttle writes: refresh at most once a day per address.
		if ( $existing && ( $existing['kind'] ?? '' ) === $kind
			&& (int) ( $existing['expires'] ?? 0 ) > $now + ( self::REGISTRY_DAYS - 1 ) * DAY_IN_SECONDS ) {
			return;
		}
		$registry[ $hash ] = array(
			'kind'             => $kind,
			// Exclusion applies from first registration forward, never
			// backwards over visits that happened before sign-in.
			'from'             => ( $existing && ( $existing['kind'] ?? '' ) === $kind && ! empty( $existing['from'] ) )
				? (int) $existing['from'] : $now,
			'expires'          => $now + self::REGISTRY_DAYS * DAY_IN_SECONDS,
			'historical_until' => $existing ? (int) ( $existing['historical_until'] ?? 0 ) : 0,
		);
		self::registry_write( self::registry_prune( $registry, $now ) );
	}

	private static function registry_prune( array $registry, int $now ): array {
		foreach ( $registry as $hash => $entry ) {
			$expires = (int) ( $entry['expires'] ?? 0 );
			$hist    = (int) ( $entry['historical_until'] ?? 0 );
			// Keep historical entries while December aggregates may be
			// recomputed; they stop excluding new visits at expiry.
			if ( $expires < $now && $hist < $now - 90 * DAY_IN_SECONDS ) {
				unset( $registry[ $hash ] );
			}
		}
		if ( count( $registry ) > self::REGISTRY_CAP ) {
			uasort(
				$registry,
				static function ( $a, $b ) {
					return max( (int) $a['expires'], (int) $a['historical_until'] )
						<=> max( (int) $b['expires'], (int) $b['historical_until'] );
				}
			);
			$registry = array_slice( $registry, -self::REGISTRY_CAP, null, true );
		}
		return $registry;
	}

	/**
	 * Registry kind for an IP at a given time: owner, internal,
	 * combined (historical, cannot be split), or null.
	 */
	public static function registry_kind_for_ip( string $ip, int $ts ): ?string {
		$registry = self::registry_read();
		$entry    = $registry[ self::ip_hash( $ip ) ] ?? null;
		if ( ! $entry ) {
			return null;
		}
		if ( $ts <= (int) ( $entry['historical_until'] ?? 0 ) ) {
			return 'combined';
		}
		if ( $ts >= (int) ( $entry['from'] ?? 0 ) && $ts < (int) ( $entry['expires'] ?? 0 ) && in_array( $entry['kind'] ?? '', array( 'owner', 'internal' ), true ) ) {
			return (string) $entry['kind'];
		}
		return null;
	}

	/** Server and loopback addresses are internal system traffic. */
	public static function is_server_ip( string $ip ): bool {
		if ( in_array( $ip, array( '127.0.0.1', '::1' ), true ) ) {
			return true;
		}
		$server = isset( $_SERVER['SERVER_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_ADDR'] ) ) : '';
		return '' !== $server && $ip === $server;
	}
}

SV_Exclusion::init();
