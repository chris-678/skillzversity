<?php
/**
 * Analytics Pro GA4 demographics bridge (Google Signals aggregates).
 * Pulls modeled age/gender aggregates from the GA4 Data API using a
 * service account the site owner provides. Credentials are stored in a
 * protected uploads folder, never in code, and never printed back.
 *
 * @package Skillzversity\Analytics
 */

namespace Skillzversity\Analytics\Pro;

defined( 'ABSPATH' ) || exit;

final class GA4_Bridge {

	const PROPERTY_OPTION = 'sv_analytics_ga4_property_id';
	const KEY_OPTION      = 'sv_analytics_ga4_key_path';
	const CACHE_KEY       = 'sv_ap_ga4_demographics';

	public static function init(): void {
		add_action( 'admin_post_sv_ap_ga4_upload', array( self::class, 'handle_upload' ) );
		add_action( 'admin_post_sv_ap_ga4_save', array( self::class, 'handle_save' ) );
	}

	public static function property_id(): string {
		return (string) get_option( self::PROPERTY_OPTION, '' );
	}

	public static function key_path(): string {
		return (string) get_option( self::KEY_OPTION, '' );
	}

	public static function is_configured(): bool {
		return '' !== self::property_id() && '' !== self::key_path() && file_exists( self::key_path() );
	}

	private static function private_dir(): string {
		$uploads = wp_upload_dir();
		$dir     = $uploads['basedir'] . '/sv-analytics-private';
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
			// Deny web access to the credentials folder.
			file_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- small guard file.
			file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		return $dir;
	}

	public static function handle_save(): void {
		if ( ! current_user_can( Dashboard_Pro::CAP ) || ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'sv_ap_ga4_save' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'sv-analytics' ) );
		}
		$pid = isset( $_POST['ga4_property_id'] ) ? preg_replace( '/[^0-9]/', '', sanitize_text_field( wp_unslash( $_POST['ga4_property_id'] ) ) ) : '';
		update_option( self::PROPERTY_OPTION, $pid, false );
		delete_transient( self::CACHE_KEY );
		wp_safe_redirect( admin_url( 'admin.php?page=sv-analytics-pro&tab=audience&ga4=saved' ) );
		exit;
	}

	public static function handle_upload(): void {
		if ( ! current_user_can( Dashboard_Pro::CAP ) || ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'sv_ap_ga4_upload' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'sv-analytics' ) );
		}
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- file upload validated below.
		if ( empty( $_FILES['ga4_key']['tmp_name'] ) || ! is_uploaded_file( $_FILES['ga4_key']['tmp_name'] ) ) {
			wp_safe_redirect( admin_url( 'admin.php?page=sv-analytics-pro&tab=audience&ga4=nofile' ) );
			exit;
		}
		$json = (string) file_get_contents( $_FILES['ga4_key']['tmp_name'] );
		// phpcs:enable
		$data = json_decode( $json, true );
		if ( ! is_array( $data ) || empty( $data['client_email'] ) || empty( $data['private_key'] ) || 'service_account' !== ( $data['type'] ?? '' ) ) {
			wp_safe_redirect( admin_url( 'admin.php?page=sv-analytics-pro&tab=audience&ga4=badkey' ) );
			exit;
		}
		$dest = self::private_dir() . '/ga4-service-account.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- credential storage in protected dir.
		file_put_contents( $dest, $json );
		@chmod( $dest, 0600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		update_option( self::KEY_OPTION, $dest, false );
		delete_transient( self::CACHE_KEY );
		wp_safe_redirect( admin_url( 'admin.php?page=sv-analytics-pro&tab=audience&ga4=uploaded' ) );
		exit;
	}

	private static function access_token(): ?string {
		$cached = get_transient( 'sv_ap_ga4_token' );
		if ( $cached ) {
			return (string) $cached;
		}
		$creds = json_decode( (string) file_get_contents( self::key_path() ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local credential file.
		if ( ! is_array( $creds ) ) {
			return null;
		}
		$now    = time();
		$header = array( 'alg' => 'RS256', 'typ' => 'JWT' );
		$claim  = array(
			'iss'   => $creds['client_email'],
			'scope' => 'https://www.googleapis.com/auth/analytics.readonly',
			'aud'   => 'https://oauth2.googleapis.com/token',
			'iat'   => $now,
			'exp'   => $now + 3600,
		);
		$b64 = static function ( $data ): string {
			return rtrim( strtr( base64_encode( is_string( $data ) ? $data : wp_json_encode( $data ) ), '+/', '-_' ), '=' );
		};
		$unsigned = $b64( $header ) . '.' . $b64( $claim );
		$key      = openssl_pkey_get_private( (string) $creds['private_key'] );
		if ( ! $key ) {
			return null;
		}
		openssl_sign( $unsigned, $signature, $key, OPENSSL_ALGO_SHA256 );
		$jwt = $unsigned . '.' . $b64( $signature );

		$response = wp_remote_post( 'https://oauth2.googleapis.com/token', array(
			'timeout' => 20,
			'body'    => array(
				'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
				'assertion'  => $jwt,
			),
		) );
		if ( is_wp_error( $response ) ) {
			return null;
		}
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( empty( $body['access_token'] ) ) {
			return null;
		}
		set_transient( 'sv_ap_ga4_token', $body['access_token'], 50 * MINUTE_IN_SECONDS );
		return (string) $body['access_token'];
	}

	/**
	 * Aggregated demographics from GA4 (Google Signals modeled data).
	 *
	 * @return array{age:array,gender:array,error:string}
	 */
	public static function demographics( string $start, string $end ): array {
		$out = array( 'age' => array(), 'gender' => array(), 'error' => '' );
		if ( ! self::is_configured() ) {
			$out['error'] = 'not_configured';
			return $out;
		}
		$cache_key = self::CACHE_KEY . '_' . md5( $start . $end );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$token = self::access_token();
		if ( ! $token ) {
			$out['error'] = 'auth_failed';
			return $out;
		}
		$url = 'https://analyticsdata.googleapis.com/v1beta/properties/' . rawurlencode( self::property_id() ) . ':runReport';
		foreach ( array( 'age' => 'userAgeBracket', 'gender' => 'userGender' ) as $key => $dimension ) {
			$response = wp_remote_post( $url, array(
				'timeout' => 30,
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode( array(
					'dateRanges' => array( array( 'startDate' => substr( $start, 0, 10 ), 'endDate' => substr( $end, 0, 10 ) ) ),
					'dimensions' => array( array( 'name' => $dimension ) ),
					'metrics'    => array( array( 'name' => 'activeUsers' ) ),
				) ),
			) );
			if ( is_wp_error( $response ) ) {
				$out['error'] = 'request_failed';
				return $out;
			}
			$body = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( ! empty( $body['error'] ) ) {
				$out['error'] = sanitize_text_field( (string) ( $body['error']['message'] ?? 'api_error' ) );
				return $out;
			}
			foreach ( (array) ( $body['rows'] ?? array() ) as $row ) {
				$out[ $key ][] = array(
					'label' => (string) ( $row['dimensionValues'][0]['value'] ?? '' ),
					'users' => (int) ( $row['metricValues'][0]['value'] ?? 0 ),
				);
			}
		}
		set_transient( $cache_key, $out, 12 * HOUR_IN_SECONDS );
		return $out;
	}
}
