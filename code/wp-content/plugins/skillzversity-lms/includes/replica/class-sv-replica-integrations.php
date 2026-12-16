<?php
/**
 * Skillzversity LMS replica — Integrations (segments 17–19).
 *
 * Google Classroom (service-account JSON + link management + course sync),
 * Zoom (Server-to-Server OAuth), Google Meet (OAuth client + Calendar API).
 *
 * Credentials live in option `sv_replica_integrations` (autoload=false);
 * secrets are encrypted at rest (AES-256-CBC keyed from wp_salt()) and are
 * never echoed back — the UI shows a "Saved" badge + masked last-4.
 *
 * Meeting creation for the course builder / live lessons:
 *   apply_filters( 'sv_replica_create_meeting', null, $platform, $args )
 *   $platform: 'zoom' | 'meet' (aliases google_meet / google-meet accepted)
 *   $args: title, starts_at (datetime string|timestamp), duration (minutes,
 *          default 60), description, timezone, host_email (Meet attendee)
 *   Returns array{join_url,start_url,id,platform} or WP_Error.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_Replica_Integrations {

	const OPTION = 'sv_replica_integrations';

	public static function register() {
		add_action( 'wp_ajax_svr_classroom_load', array( __CLASS__, 'ajax_classroom_load' ) );
		add_action( 'wp_ajax_svr_classroom_disconnect', array( __CLASS__, 'ajax_classroom_disconnect' ) );
		add_action( 'wp_ajax_svr_classroom_link_save', array( __CLASS__, 'ajax_classroom_link_save' ) );
		add_action( 'wp_ajax_svr_classroom_sync', array( __CLASS__, 'ajax_classroom_sync' ) );
		add_action( 'wp_ajax_svr_classroom_map', array( __CLASS__, 'ajax_classroom_map' ) );
		add_action( 'wp_ajax_svr_zoom_save', array( __CLASS__, 'ajax_zoom_save' ) );
		add_action( 'wp_ajax_svr_zoom_settings', array( __CLASS__, 'ajax_zoom_settings' ) );
		add_action( 'wp_ajax_svr_zoom_test', array( __CLASS__, 'ajax_zoom_test' ) );
		add_action( 'wp_ajax_svr_meet_save', array( __CLASS__, 'ajax_meet_save' ) );
		add_action( 'wp_ajax_svr_meet_disconnect', array( __CLASS__, 'ajax_meet_disconnect' ) );
		add_action( 'wp_ajax_svr_meet_settings', array( __CLASS__, 'ajax_meet_settings' ) );
		add_action( 'admin_init', array( __CLASS__, 'meet_oauth_callback' ) );
		add_filter( 'sv_replica_create_meeting', array( __CLASS__, 'create_meeting_filter' ), 10, 3 );
	}

	// ---------------------------------------------------------------------
	// Storage / crypto
	// ---------------------------------------------------------------------

	public static function data() {
		$d = get_option( self::OPTION, array() );
		return is_array( $d ) ? $d : array();
	}

	private static function save_data( $data ) {
		// autoload=false: secrets/large blobs must never be autoloaded.
		if ( false === get_option( self::OPTION, false ) ) {
			add_option( self::OPTION, $data, '', false );
		} else {
			update_option( self::OPTION, $data, false );
		}
	}

	private static function key() {
		return hash( 'sha256', wp_salt( 'auth' ) . '|' . wp_salt( 'secure_auth' ), true );
	}

	public static function encrypt( $plain ) {
		if ( ! function_exists( 'openssl_encrypt' ) ) {
			return '';
		}
		$iv  = random_bytes( 16 );
		$enc = openssl_encrypt( (string) $plain, 'aes-256-cbc', self::key(), OPENSSL_RAW_DATA, $iv );
		if ( false === $enc ) {
			return '';
		}
		return base64_encode( $iv . $enc ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	public static function decrypt( $stored ) {
		if ( ! $stored || ! function_exists( 'openssl_decrypt' ) ) {
			return '';
		}
		$raw = base64_decode( (string) $stored, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $raw || strlen( $raw ) <= 16 ) {
			return '';
		}
		$iv  = substr( $raw, 0, 16 );
		$enc = substr( $raw, 16 );
		$out = openssl_decrypt( $enc, 'aes-256-cbc', self::key(), OPENSSL_RAW_DATA, $iv );
		return false === $out ? '' : $out;
	}

	private static function masked( $plain ) {
		$plain = (string) $plain;
		if ( '' === $plain ) {
			return '';
		}
		return '••••' . substr( $plain, -4 );
	}

	/**
	 * Read a JSON credentials payload from an upload or json_text field.
	 * Falls back to the raw value when unslashing would corrupt escapes
	 * (e.g. PEM newlines in a service-account key).
	 */
	private static function posted_json() {
		if ( ! empty( $_FILES['credentials']['tmp_name'] ) && is_uploaded_file( $_FILES['credentials']['tmp_name'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			return (string) file_get_contents( $_FILES['credentials']['tmp_name'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput,WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		}
		if ( isset( $_POST['json_text'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked by caller.
			$raw = (string) $_POST['json_text']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			// Prefer the raw payload when it already decodes (unslashing a
			// payload that was never slashed would eat PEM "\n" escapes);
			// fall back to the unslashed copy for normal slashed POST data.
			if ( is_array( json_decode( $raw, true ) ) ) {
				return $raw;
			}
			return (string) wp_unslash( $raw ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		}
		return '';
	}

	private static function normalize_pem( $pem ) {
		$pem = (string) $pem;
		if ( false === strpos( $pem, "\n" ) && false !== strpos( $pem, '\n' ) ) {
			$pem = str_replace( '\n', "\n", $pem );
		}
		return trim( $pem );
	}

	private static function log( $key, $old, $new ) {
		if ( class_exists( 'SV_Replica_Core' ) ) {
			SV_Replica_Core::log_change( $key, $old, $new );
		}
	}

	// ---------------------------------------------------------------------
	// Shared UI bits
	// ---------------------------------------------------------------------

	private static function tabs( $page, $current ) {
		$tabs = array(
			'api'      => __( 'Set API', 'skillzversity-lms' ),
			'settings' => __( 'Settings', 'skillzversity-lms' ),
			'help'     => __( 'Help', 'skillzversity-lms' ),
		);
		echo '<div class="sv-rp__tabs">';
		foreach ( $tabs as $slug => $label ) {
			$url = admin_url( 'admin.php?page=' . $page . '&tab=' . $slug );
			echo '<a class="sv-rp__tab' . ( $slug === $current ? ' is-active' : '' ) . '" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</div>';
	}

	private static function faq( $items ) {
		foreach ( $items as $item ) {
			echo '<div class="sv-rp__accordion"><div class="sv-rp__accordion-head" data-svr-accordion tabindex="0" role="button" aria-expanded="false"><h3>' . esc_html( $item[0] ) . '</h3><span class="dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span></div>';
			echo '<div class="sv-rp__accordion-body" hidden>' . wp_kses_post( $item[1] ) . '</div></div>';
		}
	}

	private static function current_tab() {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'api'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return in_array( $tab, array( 'api', 'settings', 'help' ), true ) ? $tab : 'api';
	}

	private static function saved_badge( $plain ) {
		if ( '' === (string) $plain ) {
			return '';
		}
		return ' ' . SV_Replica_Core::badge( __( 'Saved', 'skillzversity-lms' ) . ' ' . self::masked( $plain ), 'green' );
	}

	// =====================================================================
	// 17. Google Classroom
	// =====================================================================

	public static function classroom() {
		$d = self::data();
		return isset( $d['classroom'] ) && is_array( $d['classroom'] ) ? $d['classroom'] : array();
	}

	public static function page_classroom() {
		SV_Replica_Core::page_open( __( 'Google Classroom', 'skillzversity-lms' ) );
		$c = self::classroom();
		$connected = ! empty( $c['project_id'] ) && ! empty( $c['private_key_enc'] );

		if ( ! $connected ) {
			SV_Replica_Core::card_open( __( 'Connect Google Classroom', 'skillzversity-lms' ) );
			echo '<div class="sv-rp__notice sv-rp__notice--info">' . esc_html__( 'Upload a Google service-account JSON key to connect. In Google Cloud Console: create (or pick) a project, enable the Google Classroom API, then IAM & Admin → Service Accounts → create a service account → Keys → Add key → JSON. The service account email must be added as a teacher/co-teacher (or the account must have domain-wide delegation) in Google Classroom for course sync to see classes.', 'skillzversity-lms' ) . '</div>';
			echo '<div class="sv-rp__dropzone" id="svr-classroom-dropzone" tabindex="0">';
			echo '<span class="dashicons dashicons-upload" aria-hidden="true"></span>';
			echo '<p>' . esc_html__( 'Drag & drop your service-account JSON file here, or', 'skillzversity-lms' ) . '</p>';
			echo '<label class="sv-rp__btn sv-rp__btn--outline" for="svr-classroom-file">' . esc_html__( 'Browse File', 'skillzversity-lms' ) . '</label>';
			echo '<input type="file" id="svr-classroom-file" accept=".json,application/json" hidden>';
			echo '<p class="sv-rp__muted" id="svr-classroom-filename"></p></div>';
			echo '<div class="sv-rp__form-actions"><button type="button" class="sv-rp__btn sv-rp__btn--primary" id="svr-classroom-load" disabled>' . esc_html__( 'Load Credentials', 'skillzversity-lms' ) . '</button></div>';
			echo '<div id="svr-classroom-result"></div>';
			SV_Replica_Core::card_close();
		} else {
			SV_Replica_Core::card_open( __( 'Google Classroom connected', 'skillzversity-lms' ) );
			echo '<div class="sv-rp__kv"><span>' . esc_html__( 'Project ID', 'skillzversity-lms' ) . '</span><strong>' . esc_html( $c['project_id'] ) . '</strong></div>';
			echo '<div class="sv-rp__kv"><span>' . esc_html__( 'Service account', 'skillzversity-lms' ) . '</span><strong>' . esc_html( $c['client_email'] ?? '' ) . '</strong></div>';
			echo '<div class="sv-rp__kv"><span>' . esc_html__( 'Connected', 'skillzversity-lms' ) . '</span><strong>' . esc_html( ! empty( $c['connected_at'] ) ? SV_Replica_Core::date_fmt( $c['connected_at'] ) : '—' ) . '</strong></div>';
			$token_ok = ! empty( $c['token_ok'] );
			echo '<div class="sv-rp__kv"><span>' . esc_html__( 'Token exchange', 'skillzversity-lms' ) . '</span><span>' . SV_Replica_Core::badge( $token_ok ? __( 'Verified', 'skillzversity-lms' ) : __( 'Not verified', 'skillzversity-lms' ), $token_ok ? 'green' : 'amber' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			if ( ! empty( $c['token_msg'] ) ) {
				echo ' <span class="sv-rp__muted">' . esc_html( $c['token_msg'] ) . '</span>';
			}
			echo '</span></div>';
			echo '<div class="sv-rp__form-actions">';
			echo '<button type="button" class="sv-rp__btn sv-rp__btn--outline" id="svr-classroom-sync">' . esc_html__( 'Sync courses', 'skillzversity-lms' ) . '</button>';
			echo '<button type="button" class="sv-rp__btn sv-rp__btn--danger" data-svr-action="svr_classroom_disconnect" data-confirm="' . esc_attr__( 'Disconnect Google Classroom? Stored credentials will be removed. Course links stay in place.', 'skillzversity-lms' ) . '" data-reload="1">' . esc_html__( 'Disconnect', 'skillzversity-lms' ) . '</button>';
			echo '</div><div id="svr-classroom-sync-result"></div>';
			SV_Replica_Core::card_close();
		}

		// Per-course Classroom links (also used by live sessions).
		SV_Replica_Core::card_open( __( 'Course Classroom links', 'skillzversity-lms' ) );
		echo '<p class="sv-rp__muted">' . esc_html__( 'Link each LMS course to its Google Classroom class. The link is stored on the course and can be used for live sessions and student shortcuts.', 'skillzversity-lms' ) . '</p>';
		$courses = get_posts( array(
			'post_type'      => 'sv_course',
			'post_status'    => array( 'publish', 'draft', 'pending', 'private' ),
			'posts_per_page' => 100,
			'orderby'        => 'title',
			'order'          => 'ASC',
		) );
		if ( ! $courses ) {
			SV_Replica_Core::empty_state( __( 'No courses yet. Create a course first, then link it to Google Classroom here.', 'skillzversity-lms' ) );
		} else {
			SV_Replica_Core::table_open( array(
				__( 'Course', 'skillzversity-lms' ),
				__( 'Google Classroom link', 'skillzversity-lms' ),
				__( 'Action', 'skillzversity-lms' ),
			), '', 'desc', false );
			foreach ( $courses as $course ) {
				$link = (string) get_post_meta( $course->ID, '_sv_classroom_url', true );
				$mapped = (string) get_post_meta( $course->ID, '_sv_classroom_course_id', true );
				echo '<tr><td><div class="sv-rp__row-title"><span>' . esc_html( $course->post_title ) . '</span></div>';
				if ( $mapped ) {
					echo '<div class="sv-rp__meta-line">' . esc_html__( 'Synced Classroom ID:', 'skillzversity-lms' ) . ' ' . esc_html( $mapped ) . '</div>';
				}
				echo '</td><td><input type="url" class="sv-rp__input svr-classroom-link" data-course="' . esc_attr( $course->ID ) . '" value="' . esc_attr( $link ) . '" placeholder="https://classroom.google.com/c/…"></td>';
				echo '<td><button type="button" class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm svr-classroom-link-save" data-course="' . esc_attr( $course->ID ) . '">' . esc_html__( 'Save', 'skillzversity-lms' ) . '</button></td></tr>';
			}
			SV_Replica_Core::table_close();
		}
		SV_Replica_Core::card_close();
		SV_Replica_Core::page_close();
	}

	public static function ajax_classroom_load() {
		SV_Replica_Core::check_ajax( 'manage_options' );
		$json = self::posted_json();
		if ( '' === trim( $json ) ) {
			SV_Replica_Core::json_err( __( 'No credentials file received. Choose the service-account JSON file and try again.', 'skillzversity-lms' ) );
		}
		$parsed = json_decode( $json, true );
		if ( ! is_array( $parsed ) ) {
			SV_Replica_Core::json_err( __( 'That file is not valid JSON. Upload the service-account key file exactly as downloaded from Google Cloud.', 'skillzversity-lms' ) );
		}
		$missing = array();
		foreach ( array( 'type', 'project_id', 'client_email', 'private_key' ) as $field ) {
			if ( empty( $parsed[ $field ] ) ) {
				$missing[] = $field;
			}
		}
		if ( $missing ) {
			SV_Replica_Core::json_err( sprintf( __( 'This JSON is missing required service-account fields: %s. Download a JSON key for a service account (not an OAuth client or API key).', 'skillzversity-lms' ), implode( ', ', $missing ) ) );
		}
		if ( 'service_account' !== $parsed['type'] ) {
			SV_Replica_Core::json_err( __( 'This JSON is not a service-account key (type must be "service_account"). Create a service account key in Google Cloud → IAM & Admin → Service Accounts → Keys.', 'skillzversity-lms' ) );
		}
		if ( ! is_email( $parsed['client_email'] ) ) {
			SV_Replica_Core::json_err( __( 'The client_email in this file is not a valid email address.', 'skillzversity-lms' ) );
		}
		$parsed['private_key'] = self::normalize_pem( $parsed['private_key'] );
		$token = self::classroom_token( $parsed['client_email'], $parsed['private_key'] );
		$token_ok = ! is_wp_error( $token );
		$token_msg = $token_ok
			? __( 'Google accepted the service-account credentials.', 'skillzversity-lms' )
			: $token->get_error_message();

		$data = self::data();
		$old_project = $data['classroom']['project_id'] ?? '';
		$data['classroom'] = array(
			'project_id'      => sanitize_text_field( $parsed['project_id'] ),
			'client_email'    => sanitize_email( $parsed['client_email'] ),
			'private_key_enc' => self::encrypt( $parsed['private_key'] ),
			'private_key_id'  => sanitize_text_field( $parsed['private_key_id'] ?? '' ),
			'connected_at'    => current_time( 'mysql' ),
			'token_ok'        => $token_ok ? 1 : 0,
			'token_msg'       => $token_msg,
		);
		self::save_data( $data );
		self::log( 'integration:classroom', $old_project, $data['classroom']['project_id'] . ' (' . ( $token_ok ? 'token verified' : 'token failed' ) . ')' );
		SV_Replica_Core::json_ok( array(
			'reload'   => true,
			'token_ok' => $token_ok,
		), $token_ok
			? __( 'Google Classroom connected and verified.', 'skillzversity-lms' )
			: sprintf( __( 'Credentials saved, but Google did not issue a token: %s Check that the Classroom API is enabled for this project and the key is active, then use Sync courses to retry.', 'skillzversity-lms' ), $token_msg ) );
	}

	/** Service-account JWT → OAuth access token. Returns token string|WP_Error. */
	public static function classroom_token( $client_email = '', $private_key = '' ) {
		if ( '' === $client_email || '' === $private_key ) {
			$c = self::classroom();
			$client_email = $c['client_email'] ?? '';
			$private_key  = self::decrypt( $c['private_key_enc'] ?? '' );
		}
		if ( '' === $client_email || '' === $private_key ) {
			return new WP_Error( 'svr_classroom_no_creds', __( 'Google Classroom is not connected yet.', 'skillzversity-lms' ) );
		}
		$now = time();
		$header = array( 'alg' => 'RS256', 'typ' => 'JWT' );
		$claims = array(
			'iss'   => $client_email,
			'scope' => 'https://www.googleapis.com/auth/classroom.courses.readonly https://www.googleapis.com/auth/classroom.rosters.readonly',
			'aud'   => 'https://oauth2.googleapis.com/token',
			'exp'   => $now + 3600,
			'iat'   => $now,
		);
		$b64 = static function ( $v ) {
			return rtrim( strtr( base64_encode( is_string( $v ) ? $v : wp_json_encode( $v ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		};
		$unsigned = $b64( $header ) . '.' . $b64( $claims );
		$signature = '';
		$pkey = openssl_pkey_get_private( $private_key );
		if ( ! $pkey || ! openssl_sign( $unsigned, $signature, $pkey, OPENSSL_ALGO_SHA256 ) ) {
			return new WP_Error( 'svr_classroom_bad_key', __( 'The private key in this file could not be used to sign the request. Re-download the JSON key from Google Cloud and try again.', 'skillzversity-lms' ) );
		}
		$jwt = $unsigned . '.' . $b64( $signature );
		$res = wp_remote_post( 'https://oauth2.googleapis.com/token', array(
			'timeout' => 20,
			'body'    => array(
				'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
				'assertion'  => $jwt,
			),
		) );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'svr_classroom_http', sprintf( __( 'Could not reach Google: %s', 'skillzversity-lms' ), $res->get_error_message() ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$body = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( 200 !== $code || empty( $body['access_token'] ) ) {
			$detail = is_array( $body ) ? ( $body['error_description'] ?? ( $body['error'] ?? '' ) ) : '';
			return new WP_Error( 'svr_classroom_token', sprintf( __( 'Google token request failed (HTTP %1$d)%2$s', 'skillzversity-lms' ), $code, $detail ? ': ' . $detail : '' ) );
		}
		return (string) $body['access_token'];
	}

	public static function ajax_classroom_disconnect() {
		SV_Replica_Core::check_ajax( 'manage_options' );
		$data = self::data();
		$old = $data['classroom']['project_id'] ?? '';
		unset( $data['classroom'] );
		self::save_data( $data );
		self::log( 'integration:classroom', $old, '' );
		SV_Replica_Core::json_ok( array( 'reload' => true ), __( 'Google Classroom disconnected.', 'skillzversity-lms' ) );
	}

	public static function ajax_classroom_link_save() {
		SV_Replica_Core::check_ajax( 'manage_options' );
		$course_id = isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$url = isset( $_POST['url'] ) ? esc_url_raw( wp_unslash( $_POST['url'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$course = get_post( $course_id );
		if ( ! $course || 'sv_course' !== $course->post_type ) {
			SV_Replica_Core::json_err( __( 'Course not found.', 'skillzversity-lms' ) );
		}
		if ( '' !== $url && ! wp_http_validate_url( $url ) ) {
			SV_Replica_Core::json_err( __( 'Enter a valid Google Classroom URL (https://classroom.google.com/…).', 'skillzversity-lms' ) );
		}
		$old = (string) get_post_meta( $course_id, '_sv_classroom_url', true );
		if ( '' === $url ) {
			delete_post_meta( $course_id, '_sv_classroom_url' );
		} else {
			update_post_meta( $course_id, '_sv_classroom_url', $url );
		}
		self::log( 'classroom_link:' . $course_id, $old, $url );
		SV_Replica_Core::json_ok( array(), __( 'Classroom link saved.', 'skillzversity-lms' ) );
	}

	public static function ajax_classroom_sync() {
		SV_Replica_Core::check_ajax( 'manage_options' );
		$token = self::classroom_token();
		if ( is_wp_error( $token ) ) {
			SV_Replica_Core::json_err( $token->get_error_message() );
		}
		$res = wp_remote_get( 'https://classroom.googleapis.com/v1/courses?pageSize=50&courseStates=ACTIVE', array(
			'timeout' => 20,
			'headers' => array( 'Authorization' => 'Bearer ' . $token ),
		) );
		if ( is_wp_error( $res ) ) {
			SV_Replica_Core::json_err( sprintf( __( 'Could not reach Google Classroom: %s', 'skillzversity-lms' ), $res->get_error_message() ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$body = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( 200 !== $code ) {
			$detail = is_array( $body ) && isset( $body['error']['message'] ) ? $body['error']['message'] : '';
			SV_Replica_Core::json_err( sprintf( __( 'Google Classroom returned HTTP %1$d%2$s. The service account may need to be added as a teacher in Classroom, or domain-wide delegation may be required.', 'skillzversity-lms' ), $code, $detail ? ': ' . $detail : '' ) );
		}
		$gcourses = isset( $body['courses'] ) && is_array( $body['courses'] ) ? $body['courses'] : array();
		$lms = get_posts( array( 'post_type' => 'sv_course', 'post_status' => array( 'publish', 'draft' ), 'posts_per_page' => 100, 'orderby' => 'title', 'order' => 'ASC' ) );
		$mapped_by_gid = array();
		foreach ( $lms as $lc ) {
			$gid = (string) get_post_meta( $lc->ID, '_sv_classroom_course_id', true );
			if ( $gid ) {
				$mapped_by_gid[ $gid ] = $lc->ID;
			}
		}
		ob_start();
		if ( ! $gcourses ) {
			echo '<div class="sv-rp__notice sv-rp__notice--info">' . esc_html__( 'Google returned no active classes for this service account. Add the service account email as a teacher/co-teacher in Google Classroom, then sync again. You can still link courses manually below.', 'skillzversity-lms' ) . '</div>';
		} else {
			SV_Replica_Core::table_open( array(
				__( 'Google Classroom class', 'skillzversity-lms' ),
				__( 'LMS course', 'skillzversity-lms' ),
				__( 'Action', 'skillzversity-lms' ),
			), '', 'desc', false );
			foreach ( $gcourses as $g ) {
				$gid = (string) ( $g['id'] ?? '' );
				echo '<tr><td><div class="sv-rp__row-title"><span>' . esc_html( $g['name'] ?? $gid ) . '</span></div><div class="sv-rp__meta-line">' . esc_html( $g['section'] ?? '' ) . '</div></td>';
				echo '<td><select class="sv-rp__select svr-classroom-map-course" data-gid="' . esc_attr( $gid ) . '" data-url="' . esc_attr( $g['alternateLink'] ?? '' ) . '"><option value="0">' . esc_html__( '— Not linked —', 'skillzversity-lms' ) . '</option>';
				foreach ( $lms as $lc ) {
					echo '<option value="' . esc_attr( $lc->ID ) . '"' . selected( $mapped_by_gid[ $gid ] ?? 0, $lc->ID, false ) . '>' . esc_html( $lc->post_title ) . '</option>';
				}
				echo '</select></td><td><button type="button" class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm svr-classroom-map-save" data-gid="' . esc_attr( $gid ) . '">' . esc_html__( 'Link', 'skillzversity-lms' ) . '</button></td></tr>';
			}
			SV_Replica_Core::table_close();
		}
		$html = ob_get_clean();
		SV_Replica_Core::json_ok( array( 'html' => $html, 'count' => count( $gcourses ) ), sprintf( __( 'Found %d Google Classroom class(es).', 'skillzversity-lms' ), count( $gcourses ) ) );
	}

	public static function ajax_classroom_map() {
		SV_Replica_Core::check_ajax( 'manage_options' );
		$gid = isset( $_POST['classroom_id'] ) ? sanitize_text_field( wp_unslash( $_POST['classroom_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$course_id = isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$url = isset( $_POST['url'] ) ? esc_url_raw( wp_unslash( $_POST['url'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( '' === $gid ) {
			SV_Replica_Core::json_err( __( 'Missing Google Classroom class.', 'skillzversity-lms' ) );
		}
		// Clear any previous mapping for this Classroom class.
		global $wpdb;
		$prev = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_sv_classroom_course_id' AND meta_value = %s", $gid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( (array) $prev as $pid ) {
			delete_post_meta( (int) $pid, '_sv_classroom_course_id' );
		}
		if ( $course_id ) {
			$course = get_post( $course_id );
			if ( ! $course || 'sv_course' !== $course->post_type ) {
				SV_Replica_Core::json_err( __( 'Course not found.', 'skillzversity-lms' ) );
			}
			update_post_meta( $course_id, '_sv_classroom_course_id', $gid );
			if ( $url ) {
				update_post_meta( $course_id, '_sv_classroom_url', $url );
			}
			self::log( 'classroom_map:' . $course_id, '', $gid );
			SV_Replica_Core::json_ok( array( 'reload' => true ), __( 'Course linked to Google Classroom.', 'skillzversity-lms' ) );
		}
		SV_Replica_Core::json_ok( array( 'reload' => true ), __( 'Classroom link removed.', 'skillzversity-lms' ) );
	}

	// =====================================================================
	// 18. Zoom
	// =====================================================================

	public static function zoom() {
		$d = self::data();
		return isset( $d['zoom'] ) && is_array( $d['zoom'] ) ? $d['zoom'] : array();
	}

	public static function zoom_settings() {
		$z = self::zoom();
		$s = isset( $z['settings'] ) && is_array( $z['settings'] ) ? $z['settings'] : array();
		return array_merge( array(
			'host_video'        => 1,
			'participant_video' => 0,
			'join_before_host'  => 0,
			'mute_on_entry'     => 1,
			'waiting_room'      => 1,
			'auto_recording'    => 'none',
		), $s );
	}

	public static function page_zoom() {
		SV_Replica_Core::page_open( __( 'Zoom', 'skillzversity-lms' ) );
		$tab = self::current_tab();
		self::tabs( 'sv-zoom', $tab );
		$z = self::zoom();
		$saved = ! empty( $z['account_id'] ) && ! empty( $z['client_id'] ) && ! empty( $z['client_secret_enc'] );

		if ( 'api' === $tab ) {
			SV_Replica_Core::card_open( __( 'Zoom Server-to-Server OAuth', 'skillzversity-lms' ) );
			echo '<p class="sv-rp__muted">' . esc_html__( 'Create a Server-to-Server OAuth app in the Zoom Marketplace, then paste its credentials here. Saving tests the connection against Zoom right away.', 'skillzversity-lms' ) . '</p>';
			if ( ! empty( $z['last_test_msg'] ) ) {
				echo '<div class="sv-rp__notice sv-rp__notice--' . ( ! empty( $z['last_test_ok'] ) ? 'success' : 'error' ) . '">' . esc_html( $z['last_test_msg'] ) . '</div>';
			}
			SV_Replica_Core::field_row( __( 'Account ID', 'skillzversity-lms' ), __( 'From your Zoom Marketplace Server-to-Server OAuth app.', 'skillzversity-lms' ),
				'<input type="text" class="sv-rp__input" id="svr-zoom-account" value="' . esc_attr( $z['account_id'] ?? '' ) . '" autocomplete="off">' );
			SV_Replica_Core::field_row( __( 'Client ID', 'skillzversity-lms' ), '',
				'<input type="text" class="sv-rp__input" id="svr-zoom-client" value="' . esc_attr( $z['client_id'] ?? '' ) . '" autocomplete="off">' );
			SV_Replica_Core::field_row( __( 'Client Secret', 'skillzversity-lms' ), __( 'Stored encrypted. Leave blank to keep the saved secret.', 'skillzversity-lms' ),
				'<input type="password" class="sv-rp__input" id="svr-zoom-secret" value="" placeholder="' . esc_attr( $saved ? self::masked( self::decrypt( $z['client_secret_enc'] ) ) : '' ) . '" autocomplete="new-password">' . self::saved_badge( $saved ? self::decrypt( $z['client_secret_enc'] ) : '' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<div class="sv-rp__form-actions"><button type="button" class="sv-rp__btn sv-rp__btn--primary" id="svr-zoom-save">' . esc_html__( 'Save & Test Connection', 'skillzversity-lms' ) . '</button>';
			if ( $saved ) {
				echo '<button type="button" class="sv-rp__btn sv-rp__btn--outline" id="svr-zoom-test">' . esc_html__( 'Test again', 'skillzversity-lms' ) . '</button>';
			}
			echo '</div><div id="svr-zoom-result"></div>';
			echo '<p class="sv-rp__muted">' . esc_html__( 'Marketplace docs:', 'skillzversity-lms' ) . ' <a href="https://marketplace.zoom.us/" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Zoom Marketplace', 'skillzversity-lms' ) . '</a> · <a href="https://developers.zoom.us/docs/internal-apps/s2s-oauth/" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Server-to-Server OAuth guide', 'skillzversity-lms' ) . '</a> · <a href="https://developers.zoom.us/docs/api/rest/reference/zoom-api/methods/#operation/meetingCreate" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Create meeting API', 'skillzversity-lms' ) . '</a></p>';
			SV_Replica_Core::card_close();
		} elseif ( 'settings' === $tab ) {
			SV_Replica_Core::card_open( __( 'Meeting defaults', 'skillzversity-lms' ) );
			if ( ! $saved ) {
				echo '<div class="sv-rp__notice sv-rp__notice--info">' . esc_html__( 'Save your Zoom API credentials on the Set API tab first — meeting defaults unlock once Zoom is connected.', 'skillzversity-lms' ) . '</div>';
			}
			$s = self::zoom_settings();
			$dis = $saved ? '' : ' disabled';
			$toggles = array(
				'host_video'        => array( __( 'Host video', 'skillzversity-lms' ), __( 'Start meetings with the host camera on.', 'skillzversity-lms' ) ),
				'participant_video' => array( __( 'Participant video', 'skillzversity-lms' ), __( 'Start meetings with participant cameras on.', 'skillzversity-lms' ) ),
				'join_before_host'  => array( __( 'Join before host', 'skillzversity-lms' ), __( 'Let students join before the instructor arrives.', 'skillzversity-lms' ) ),
				'mute_on_entry'     => array( __( 'Mute on entry', 'skillzversity-lms' ), __( 'Mute participants when they join.', 'skillzversity-lms' ) ),
				'waiting_room'      => array( __( 'Waiting room', 'skillzversity-lms' ), __( 'Hold participants in the waiting room until admitted.', 'skillzversity-lms' ) ),
			);
			foreach ( $toggles as $key => $meta ) {
				SV_Replica_Core::field_row( $meta[0], $meta[1],
					SV_Replica_Core::toggle( 'zoom_' . $key, ! empty( $s[ $key ] ), array( 'data-zoom-setting' => $key ) + ( $saved ? array() : array( 'disabled' => 'disabled' ) ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
			$rec = '<select class="sv-rp__select" id="svr-zoom-recording"' . $dis . '>';
			foreach ( array( 'none' => __( 'No recording', 'skillzversity-lms' ), 'local' => __( 'Record locally', 'skillzversity-lms' ), 'cloud' => __( 'Record to Zoom cloud', 'skillzversity-lms' ) ) as $v => $label ) {
				$rec .= '<option value="' . esc_attr( $v ) . '"' . selected( $s['auto_recording'], $v, false ) . '>' . esc_html( $label ) . '</option>';
			}
			$rec .= '</select>';
			SV_Replica_Core::field_row( __( 'Automatic recording', 'skillzversity-lms' ), __( 'Applied to meetings created from the LMS.', 'skillzversity-lms' ), $rec );
			echo '<div class="sv-rp__form-actions"><button type="button" class="sv-rp__btn sv-rp__btn--primary" id="svr-zoom-settings-save"' . $dis . '>' . esc_html__( 'Save Settings', 'skillzversity-lms' ) . '</button></div>';
			SV_Replica_Core::card_close();
		} else {
			self::faq( array(
				array( __( 'How do I create the Zoom app?', 'skillzversity-lms' ), '<p>' . esc_html__( 'Go to marketplace.zoom.us → Develop → Build App → Server-to-Server OAuth. Name the app, then copy the Account ID, Client ID and Client Secret from the App Credentials page into the Set API tab here.', 'skillzversity-lms' ) . '</p>' ),
				array( __( 'Which scopes does the app need?', 'skillzversity-lms' ), '<p>' . esc_html__( 'Add the meeting scopes, at minimum meeting:write (create meetings). If your Zoom account uses granular scopes, add meeting:write:meeting (or meeting:write:admin) plus user:read:user so the connection test can identify the account. Activate the app after adding scopes.', 'skillzversity-lms' ) . '</p>' ),
				array( __( 'Why did the connection test fail?', 'skillzversity-lms' ), '<p>' . esc_html__( 'Common causes: the app is not activated yet, a scope is missing, or the Account ID belongs to a different Zoom account than the Client ID/Secret. The exact Zoom error is shown on the Set API tab after saving.', 'skillzversity-lms' ) . '</p>' ),
				array( __( 'How are meetings created?', 'skillzversity-lms' ), '<p>' . esc_html__( 'When you schedule a Zoom live lesson in the course builder, the LMS creates a scheduled Zoom meeting with your defaults above and stores the join link on the lesson. Students see a Join button shortly before the start time.', 'skillzversity-lms' ) . '</p>' ),
			) );
		}
		SV_Replica_Core::page_close();
	}

	/** Zoom S2S OAuth token. Returns token string|WP_Error. */
	public static function zoom_token() {
		$z = self::zoom();
		$account = $z['account_id'] ?? '';
		$client  = $z['client_id'] ?? '';
		$secret  = self::decrypt( $z['client_secret_enc'] ?? '' );
		if ( '' === $account || '' === $client || '' === $secret ) {
			return new WP_Error( 'svr_zoom_no_creds', __( 'Zoom is not connected yet. Add your Server-to-Server OAuth credentials first.', 'skillzversity-lms' ) );
		}
		$res = wp_remote_post( 'https://zoom.us/oauth/token', array(
			'timeout' => 20,
			'headers' => array(
				'Authorization' => 'Basic ' . base64_encode( $client . ':' . $secret ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
				'Content-Type'  => 'application/x-www-form-urlencoded',
			),
			'body' => array(
				'grant_type' => 'account_credentials',
				'account_id' => $account,
			),
		) );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'svr_zoom_http', sprintf( __( 'Could not reach Zoom: %s', 'skillzversity-lms' ), $res->get_error_message() ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$body = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( 200 !== $code || empty( $body['access_token'] ) ) {
			$detail = is_array( $body ) ? trim( ( $body['reason'] ?? '' ) . ' ' . ( $body['error'] ?? '' ) ) : '';
			return new WP_Error( 'svr_zoom_token', sprintf( __( 'Zoom rejected the credentials (HTTP %1$d)%2$s. Check the Account ID, Client ID/Secret, and that the app is activated with meeting scopes.', 'skillzversity-lms' ), $code, $detail ? ': ' . $detail : '' ) );
		}
		return (string) $body['access_token'];
	}

	public static function ajax_zoom_save() {
		SV_Replica_Core::check_ajax( 'manage_options' );
		$account = isset( $_POST['account_id'] ) ? sanitize_text_field( wp_unslash( $_POST['account_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$client  = isset( $_POST['client_id'] ) ? sanitize_text_field( wp_unslash( $_POST['client_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$secret  = isset( $_POST['client_secret'] ) ? (string) wp_unslash( $_POST['client_secret'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput
		$data = self::data();
		$z = isset( $data['zoom'] ) && is_array( $data['zoom'] ) ? $data['zoom'] : array();
		if ( '' === $account || '' === $client ) {
			SV_Replica_Core::json_err( __( 'Enter the Zoom Account ID and Client ID.', 'skillzversity-lms' ) );
		}
		if ( '' === $secret && empty( $z['client_secret_enc'] ) ) {
			SV_Replica_Core::json_err( __( 'Enter the Zoom Client Secret.', 'skillzversity-lms' ) );
		}
		$old_account = $z['account_id'] ?? '';
		$z['account_id'] = $account;
		$z['client_id']  = $client;
		if ( '' !== $secret ) {
			$z['client_secret_enc'] = self::encrypt( $secret );
		}
		$data['zoom'] = $z;
		self::save_data( $data );
		$token = self::zoom_token();
		$ok = ! is_wp_error( $token );
		$msg = $ok ? __( 'Zoom connected — token request succeeded.', 'skillzversity-lms' ) : $token->get_error_message();
		$data = self::data();
		$data['zoom']['last_test_ok']  = $ok ? 1 : 0;
		$data['zoom']['last_test_msg'] = $msg;
		$data['zoom']['last_test_at']  = current_time( 'mysql' );
		self::save_data( $data );
		self::log( 'integration:zoom', $old_account, $account . ' (' . ( $ok ? 'token verified' : 'token failed' ) . ')' );
		if ( ! $ok ) {
			SV_Replica_Core::json_err( sprintf( __( 'Credentials saved, but the Zoom connection test failed: %s', 'skillzversity-lms' ), $msg ) );
		}
		SV_Replica_Core::json_ok( array( 'reload' => true ), $msg );
	}

	public static function ajax_zoom_test() {
		SV_Replica_Core::check_ajax( 'manage_options' );
		$token = self::zoom_token();
		if ( is_wp_error( $token ) ) {
			SV_Replica_Core::json_err( $token->get_error_message() );
		}
		SV_Replica_Core::json_ok( array(), __( 'Zoom connection works — token request succeeded.', 'skillzversity-lms' ) );
	}

	public static function ajax_zoom_settings() {
		SV_Replica_Core::check_ajax( 'manage_options' );
		$z = self::zoom();
		if ( empty( $z['client_secret_enc'] ) ) {
			SV_Replica_Core::json_err( __( 'Save your Zoom API credentials first.', 'skillzversity-lms' ) );
		}
		$old = self::zoom_settings();
		$new = array(
			'host_video'        => ! empty( $_POST['host_video'] ) ? 1 : 0, // phpcs:ignore WordPress.Security.NonceVerification.Missing
			'participant_video' => ! empty( $_POST['participant_video'] ) ? 1 : 0, // phpcs:ignore WordPress.Security.NonceVerification.Missing
			'join_before_host'  => ! empty( $_POST['join_before_host'] ) ? 1 : 0, // phpcs:ignore WordPress.Security.NonceVerification.Missing
			'mute_on_entry'     => ! empty( $_POST['mute_on_entry'] ) ? 1 : 0, // phpcs:ignore WordPress.Security.NonceVerification.Missing
			'waiting_room'      => ! empty( $_POST['waiting_room'] ) ? 1 : 0, // phpcs:ignore WordPress.Security.NonceVerification.Missing
			'auto_recording'    => isset( $_POST['auto_recording'] ) && in_array( sanitize_key( wp_unslash( $_POST['auto_recording'] ) ), array( 'none', 'local', 'cloud' ), true ) ? sanitize_key( wp_unslash( $_POST['auto_recording'] ) ) : 'none', // phpcs:ignore WordPress.Security.NonceVerification.Missing
		);
		$data = self::data();
		$data['zoom']['settings'] = $new;
		self::save_data( $data );
		self::log( 'integration:zoom_settings', wp_json_encode( $old ), wp_json_encode( $new ) );
		SV_Replica_Core::json_ok( array(), __( 'Zoom meeting defaults saved.', 'skillzversity-lms' ) );
	}

	public static function zoom_create_meeting( $args ) {
		$token = self::zoom_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$s = self::zoom_settings();
		$starts = isset( $args['starts_at'] ) ? ( is_numeric( $args['starts_at'] ) ? (int) $args['starts_at'] : strtotime( (string) $args['starts_at'] ) ) : time();
		$duration = isset( $args['duration'] ) ? max( 1, (int) $args['duration'] ) : 60;
		$payload = array(
			'topic'      => sanitize_text_field( $args['title'] ?? __( 'Live class', 'skillzversity-lms' ) ),
			'type'       => 2, // scheduled
			'start_time' => gmdate( 'Y-m-d\TH:i:s\Z', $starts ?: time() ),
			'duration'   => $duration,
			'timezone'   => sanitize_text_field( $args['timezone'] ?? wp_timezone_string() ),
			'agenda'     => sanitize_textarea_field( $args['description'] ?? '' ),
			'settings'   => array(
				'host_video'        => ! empty( $s['host_video'] ),
				'participant_video' => ! empty( $s['participant_video'] ),
				'join_before_host'  => ! empty( $s['join_before_host'] ),
				'mute_upon_entry'   => ! empty( $s['mute_on_entry'] ),
				'waiting_room'      => ! empty( $s['waiting_room'] ),
				'auto_recording'    => $s['auto_recording'],
			),
		);
		$res = wp_remote_post( 'https://api.zoom.us/v2/users/me/meetings', array(
			'timeout' => 25,
			'headers' => array(
				'Authorization' => 'Bearer ' . $token,
				'Content-Type'  => 'application/json',
			),
			'body' => wp_json_encode( $payload ),
		) );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'svr_zoom_http', sprintf( __( 'Could not reach Zoom: %s', 'skillzversity-lms' ), $res->get_error_message() ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$body = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( ( 200 !== $code && 201 !== $code ) || empty( $body['join_url'] ) ) {
			$detail = is_array( $body ) ? ( $body['message'] ?? '' ) : '';
			return new WP_Error( 'svr_zoom_meeting', sprintf( __( 'Zoom could not create the meeting (HTTP %1$d)%2$s', 'skillzversity-lms' ), $code, $detail ? ': ' . $detail : '' ) );
		}
		return array(
			'platform'  => 'zoom',
			'id'        => (string) ( $body['id'] ?? '' ),
			'join_url'  => esc_url_raw( $body['join_url'] ),
			'start_url' => esc_url_raw( $body['start_url'] ?? '' ),
		);
	}

	// =====================================================================
	// 19. Google Meet
	// =====================================================================

	public static function meet() {
		$d = self::data();
		return isset( $d['meet'] ) && is_array( $d['meet'] ) ? $d['meet'] : array();
	}

	public static function meet_settings() {
		$m = self::meet();
		$s = isset( $m['settings'] ) && is_array( $m['settings'] ) ? $m['settings'] : array();
		return array_merge( array(
			'create_by_default' => 1,
			'send_invites'      => 0,
			'default_duration'  => 60,
		), $s );
	}

	public static function meet_redirect_uri() {
		return admin_url( 'admin.php?page=sv-google-meet&sv_meet_oauth=1' );
	}

	public static function page_meet() {
		SV_Replica_Core::page_open( __( 'Google Meet', 'skillzversity-lms' ) );
		$tab = self::current_tab();
		self::tabs( 'sv-google-meet', $tab );
		$m = self::meet();
		$connected = ! empty( $m['refresh_token_enc'] );
		$has_client = ! empty( $m['client_id'] ) && ! empty( $m['client_secret_enc'] );

		$notice = get_transient( 'svr_meet_notice_' . get_current_user_id() );
		if ( $notice ) {
			delete_transient( 'svr_meet_notice_' . get_current_user_id() );
			echo '<div class="sv-rp__notice sv-rp__notice--' . esc_attr( $notice['type'] ?? 'info' ) . '">' . esc_html( $notice['msg'] ?? '' ) . '</div>';
		}

		if ( 'api' === $tab ) {
			SV_Replica_Core::card_open( __( 'Google Meet API', 'skillzversity-lms' ) );
			if ( $connected ) {
				echo '<div class="sv-rp__notice sv-rp__notice--success">' . esc_html__( 'Google Meet is connected. Live lessons can create Meet links automatically.', 'skillzversity-lms' ) . '</div>';
				echo '<div class="sv-rp__kv"><span>' . esc_html__( 'Google account', 'skillzversity-lms' ) . '</span><strong>' . esc_html( $m['account_email'] ?? '' ) . '</strong></div>';
				echo '<div class="sv-rp__kv"><span>' . esc_html__( 'Connected', 'skillzversity-lms' ) . '</span><strong>' . esc_html( ! empty( $m['connected_at'] ) ? SV_Replica_Core::date_fmt( $m['connected_at'] ) : '—' ) . '</strong></div>';
				echo '<div class="sv-rp__form-actions"><button type="button" class="sv-rp__btn sv-rp__btn--danger" data-svr-action="svr_meet_disconnect" data-confirm="' . esc_attr__( 'Disconnect Google Meet? The stored refresh token will be removed.', 'skillzversity-lms' ) . '" data-reload="1">' . esc_html__( 'Disconnect', 'skillzversity-lms' ) . '</button></div>';
			} else {
				echo '<p class="sv-rp__muted">' . esc_html__( 'Upload an OAuth client JSON from Google Cloud (APIs & Services → Credentials → OAuth client ID → Web application), add the redirect URI below to that client, then Save & Connect to authorize with your Google account.', 'skillzversity-lms' ) . '</p>';
				echo '<div class="sv-rp__dropzone" id="svr-meet-dropzone" tabindex="0">';
				echo '<span class="dashicons dashicons-upload" aria-hidden="true"></span>';
				echo '<p>' . esc_html__( 'Drag & drop your OAuth client JSON file here, or', 'skillzversity-lms' ) . '</p>';
				echo '<label class="sv-rp__btn sv-rp__btn--outline" for="svr-meet-file">' . esc_html__( 'Browse File', 'skillzversity-lms' ) . '</label>';
				echo '<input type="file" id="svr-meet-file" accept=".json,application/json" hidden>';
				echo '<p class="sv-rp__muted" id="svr-meet-filename">' . ( $has_client ? esc_html__( 'OAuth client already saved — upload again only to replace it.', 'skillzversity-lms' ) : '' ) . '</p></div>';
				SV_Replica_Core::field_row( __( 'Redirect URI', 'skillzversity-lms' ), __( 'Add this exact URI to your Google OAuth client\'s Authorized redirect URIs.', 'skillzversity-lms' ),
					'<input type="text" class="sv-rp__input" id="svr-meet-redirect" value="' . esc_attr( self::meet_redirect_uri() ) . '" readonly> <button type="button" class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" id="svr-meet-copy">' . esc_html__( 'Copy', 'skillzversity-lms' ) . '</button>' );
				if ( $has_client ) {
					echo '<div class="sv-rp__kv"><span>' . esc_html__( 'OAuth client', 'skillzversity-lms' ) . '</span><span>' . SV_Replica_Core::badge( __( 'Saved', 'skillzversity-lms' ) . ' ' . self::masked( self::decrypt( $m['client_secret_enc'] ) ), 'green' ) . '</span></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				}
				echo '<div class="sv-rp__form-actions"><button type="button" class="sv-rp__btn sv-rp__btn--primary" id="svr-meet-connect"' . ( $has_client ? '' : ' disabled' ) . '>' . esc_html__( 'Save & Connect', 'skillzversity-lms' ) . '</button></div>';
				echo '<div id="svr-meet-result"></div>';
			}
			SV_Replica_Core::card_close();
		} elseif ( 'settings' === $tab ) {
			SV_Replica_Core::card_open( __( 'Meeting defaults', 'skillzversity-lms' ) );
			if ( ! $connected ) {
				echo '<div class="sv-rp__notice sv-rp__notice--info">' . esc_html__( 'Connect Google Meet on the Set API tab first — these defaults unlock once a Google account is connected.', 'skillzversity-lms' ) . '</div>';
			}
			$s = self::meet_settings();
			$dis = $connected ? '' : ' disabled';
			SV_Replica_Core::field_row( __( 'Create Meet link by default', 'skillzversity-lms' ), __( 'Pre-select Google Meet when scheduling a live lesson.', 'skillzversity-lms' ),
				SV_Replica_Core::toggle( 'meet_create_by_default', ! empty( $s['create_by_default'] ), array( 'data-meet-setting' => 'create_by_default' ) + ( $connected ? array() : array( 'disabled' => 'disabled' ) ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			SV_Replica_Core::field_row( __( 'Send calendar invites', 'skillzversity-lms' ), __( 'Email a Google Calendar invite to the host when a Meet lesson is created.', 'skillzversity-lms' ),
				SV_Replica_Core::toggle( 'meet_send_invites', ! empty( $s['send_invites'] ), array( 'data-meet-setting' => 'send_invites' ) + ( $connected ? array() : array( 'disabled' => 'disabled' ) ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			SV_Replica_Core::field_row( __( 'Default duration (minutes)', 'skillzversity-lms' ), '',
				'<input type="number" class="sv-rp__input sv-rp__input--num" id="svr-meet-duration" min="5" max="480" value="' . esc_attr( $s['default_duration'] ) . '"' . $dis . '>' );
			echo '<div class="sv-rp__form-actions"><button type="button" class="sv-rp__btn sv-rp__btn--primary" id="svr-meet-settings-save"' . $dis . '>' . esc_html__( 'Save Settings', 'skillzversity-lms' ) . '</button></div>';
			SV_Replica_Core::card_close();
		} else {
			self::faq( array(
				array( __( 'How do I create the Google OAuth client?', 'skillzversity-lms' ), '<p>' . esc_html__( 'In Google Cloud Console: enable the Google Calendar API, then APIs & Services → Credentials → Create credentials → OAuth client ID → Web application. Add the Redirect URI from the Set API tab under Authorized redirect URIs, save, and download the JSON.', 'skillzversity-lms' ) . '</p>' ),
				array( __( 'Which Google account should I connect?', 'skillzversity-lms' ), '<p>' . esc_html__( 'Connect the Google Workspace (or Gmail) account that should own the Meet links. Meetings are created as Calendar events on that account\'s primary calendar with a Meet conference attached.', 'skillzversity-lms' ) . '</p>' ),
				array( __( 'Why does Google show an "unverified app" warning?', 'skillzversity-lms' ), '<p>' . esc_html__( 'Until your OAuth consent screen is published/verified, Google warns account holders. For your own account you can continue via Advanced → Go to app. Publish the consent screen to remove the warning for other hosts.', 'skillzversity-lms' ) . '</p>' ),
				array( __( 'How are Meet links created?', 'skillzversity-lms' ), '<p>' . esc_html__( 'Scheduling a Google Meet live lesson creates a Calendar event with conference data; Google returns the Meet join link, which the LMS stores on the lesson for students.', 'skillzversity-lms' ) . '</p>' ),
			) );
		}
		SV_Replica_Core::page_close();
	}

	public static function meet_auth_url() {
		$m = self::meet();
		if ( empty( $m['client_id'] ) ) {
			return new WP_Error( 'svr_meet_no_client', __( 'Upload the OAuth client JSON first.', 'skillzversity-lms' ) );
		}
		$state = wp_generate_password( 24, false );
		set_transient( 'svr_meet_state_' . get_current_user_id(), $state, 15 * MINUTE_IN_SECONDS );
		return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query( array(
			'client_id'     => $m['client_id'],
			'redirect_uri'  => self::meet_redirect_uri(),
			'response_type' => 'code',
			'scope'         => 'https://www.googleapis.com/auth/calendar.events https://www.googleapis.com/auth/userinfo.email',
			'access_type'   => 'offline',
			'prompt'        => 'consent',
			'state'         => $state,
		) );
	}

	public static function ajax_meet_save() {
		SV_Replica_Core::check_ajax( 'manage_options' );
		$json = self::posted_json();
		if ( '' !== trim( $json ) ) {
			$parsed = json_decode( $json, true );
			$client = is_array( $parsed ) ? ( $parsed['web'] ?? ( $parsed['installed'] ?? null ) ) : null;
			if ( ! is_array( $client ) || empty( $client['client_id'] ) || empty( $client['client_secret'] ) ) {
				SV_Replica_Core::json_err( __( 'That file does not look like a Google OAuth client JSON. Download the JSON for a "Web application" OAuth client (it contains a "web" object with client_id and client_secret).', 'skillzversity-lms' ) );
			}
			$data = self::data();
			$old = $data['meet']['client_id'] ?? '';
			$data['meet'] = array_merge( isset( $data['meet'] ) && is_array( $data['meet'] ) ? $data['meet'] : array(), array(
				'client_id'         => sanitize_text_field( $client['client_id'] ),
				'client_secret_enc' => self::encrypt( $client['client_secret'] ),
			) );
			self::save_data( $data );
			self::log( 'integration:meet_client', self::masked( $old ), self::masked( $client['client_id'] ) );
		}
		$url = self::meet_auth_url();
		if ( is_wp_error( $url ) ) {
			SV_Replica_Core::json_err( $url->get_error_message() );
		}
		SV_Replica_Core::json_ok( array( 'auth_url' => $url ), __( 'Redirecting to Google to authorize…', 'skillzversity-lms' ) );
	}

	public static function meet_oauth_callback() {
		if ( ! isset( $_GET['sv_meet_oauth'] ) || ! isset( $_GET['page'] ) || 'sv-google-meet' !== sanitize_key( wp_unslash( $_GET['page'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$uid = get_current_user_id();
		$fail = static function ( $msg ) use ( $uid ) {
			set_transient( 'svr_meet_notice_' . $uid, array( 'type' => 'error', 'msg' => $msg ), 5 * MINUTE_IN_SECONDS );
			wp_safe_redirect( admin_url( 'admin.php?page=sv-google-meet&tab=api' ) );
			exit;
		};
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$expected = (string) get_transient( 'svr_meet_state_' . $uid );
		delete_transient( 'svr_meet_state_' . $uid );
		if ( '' === $state || '' === $expected || ! hash_equals( $expected, $state ) ) {
			$fail( __( 'Google authorization could not be verified (state mismatch). Please try connecting again.', 'skillzversity-lms' ) );
		}
		if ( isset( $_GET['error'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$fail( sprintf( __( 'Google authorization was cancelled or denied: %s', 'skillzversity-lms' ), sanitize_text_field( wp_unslash( $_GET['error'] ) ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
		$code = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( '' === $code ) {
			$fail( __( 'Google did not return an authorization code. Please try connecting again.', 'skillzversity-lms' ) );
		}
		$m = self::meet();
		$res = wp_remote_post( 'https://oauth2.googleapis.com/token', array(
			'timeout' => 20,
			'body'    => array(
				'code'          => $code,
				'client_id'     => $m['client_id'] ?? '',
				'client_secret' => self::decrypt( $m['client_secret_enc'] ?? '' ),
				'redirect_uri'  => self::meet_redirect_uri(),
				'grant_type'    => 'authorization_code',
			),
		) );
		if ( is_wp_error( $res ) ) {
			$fail( sprintf( __( 'Could not reach Google to finish connecting: %s', 'skillzversity-lms' ), $res->get_error_message() ) );
		}
		$body = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( empty( $body['access_token'] ) ) {
			$detail = is_array( $body ) ? ( $body['error_description'] ?? ( $body['error'] ?? '' ) ) : '';
			$fail( sprintf( __( 'Google token exchange failed%s. Confirm the Redirect URI in Google Cloud matches exactly, then try again.', 'skillzversity-lms' ), $detail ? ': ' . $detail : '' ) );
		}
		if ( empty( $body['refresh_token'] ) ) {
			$fail( __( 'Google did not return a refresh token. Remove this app\'s access at myaccount.google.com/permissions, then connect again so Google issues a fresh refresh token.', 'skillzversity-lms' ) );
		}
		$email = '';
		$info = wp_remote_get( 'https://openidconnect.googleapis.com/v1/userinfo', array(
			'timeout' => 15,
			'headers' => array( 'Authorization' => 'Bearer ' . $body['access_token'] ),
		) );
		if ( ! is_wp_error( $info ) ) {
			$info_body = json_decode( (string) wp_remote_retrieve_body( $info ), true );
			$email = is_array( $info_body ) ? sanitize_email( $info_body['email'] ?? '' ) : '';
		}
		$data = self::data();
		$data['meet']['refresh_token_enc'] = self::encrypt( $body['refresh_token'] );
		$data['meet']['account_email']     = $email;
		$data['meet']['connected_at']      = current_time( 'mysql' );
		self::save_data( $data );
		self::log( 'integration:meet', '', $email );
		set_transient( 'svr_meet_notice_' . $uid, array( 'type' => 'success', 'msg' => __( 'Google Meet connected successfully.', 'skillzversity-lms' ) ), 5 * MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'admin.php?page=sv-google-meet&tab=api' ) );
		exit;
	}

	public static function ajax_meet_disconnect() {
		SV_Replica_Core::check_ajax( 'manage_options' );
		$data = self::data();
		$old = $data['meet']['account_email'] ?? '';
		if ( isset( $data['meet'] ) ) {
			unset( $data['meet']['refresh_token_enc'], $data['meet']['account_email'], $data['meet']['connected_at'] );
		}
		self::save_data( $data );
		self::log( 'integration:meet', $old, '' );
		SV_Replica_Core::json_ok( array( 'reload' => true ), __( 'Google Meet disconnected.', 'skillzversity-lms' ) );
	}

	public static function ajax_meet_settings() {
		SV_Replica_Core::check_ajax( 'manage_options' );
		$m = self::meet();
		if ( empty( $m['refresh_token_enc'] ) ) {
			SV_Replica_Core::json_err( __( 'Connect Google Meet first.', 'skillzversity-lms' ) );
		}
		$old = self::meet_settings();
		$new = array(
			'create_by_default' => ! empty( $_POST['create_by_default'] ) ? 1 : 0, // phpcs:ignore WordPress.Security.NonceVerification.Missing
			'send_invites'      => ! empty( $_POST['send_invites'] ) ? 1 : 0, // phpcs:ignore WordPress.Security.NonceVerification.Missing
			'default_duration'  => isset( $_POST['default_duration'] ) ? max( 5, min( 480, absint( $_POST['default_duration'] ) ) ) : 60, // phpcs:ignore WordPress.Security.NonceVerification.Missing
		);
		$data = self::data();
		$data['meet']['settings'] = $new;
		self::save_data( $data );
		self::log( 'integration:meet_settings', wp_json_encode( $old ), wp_json_encode( $new ) );
		SV_Replica_Core::json_ok( array(), __( 'Google Meet defaults saved.', 'skillzversity-lms' ) );
	}

	public static function meet_access_token() {
		$m = self::meet();
		$refresh = self::decrypt( $m['refresh_token_enc'] ?? '' );
		if ( '' === $refresh ) {
			return new WP_Error( 'svr_meet_no_token', __( 'Google Meet is not connected yet.', 'skillzversity-lms' ) );
		}
		$res = wp_remote_post( 'https://oauth2.googleapis.com/token', array(
			'timeout' => 20,
			'body'    => array(
				'client_id'     => $m['client_id'] ?? '',
				'client_secret' => self::decrypt( $m['client_secret_enc'] ?? '' ),
				'refresh_token' => $refresh,
				'grant_type'    => 'refresh_token',
			),
		) );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'svr_meet_http', sprintf( __( 'Could not reach Google: %s', 'skillzversity-lms' ), $res->get_error_message() ) );
		}
		$body = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( empty( $body['access_token'] ) ) {
			$detail = is_array( $body ) ? ( $body['error_description'] ?? ( $body['error'] ?? '' ) ) : '';
			return new WP_Error( 'svr_meet_token', sprintf( __( 'Google Meet access token refresh failed%s. Reconnect Google Meet on the Set API tab.', 'skillzversity-lms' ), $detail ? ': ' . $detail : '' ) );
		}
		return (string) $body['access_token'];
	}

	public static function meet_create_meeting( $args ) {
		$token = self::meet_access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$s = self::meet_settings();
		$starts = isset( $args['starts_at'] ) ? ( is_numeric( $args['starts_at'] ) ? (int) $args['starts_at'] : strtotime( (string) $args['starts_at'] ) ) : time();
		$duration = isset( $args['duration'] ) ? max( 1, (int) $args['duration'] ) : (int) $s['default_duration'];
		$tz = sanitize_text_field( $args['timezone'] ?? wp_timezone_string() );
		$event = array(
			'summary'     => sanitize_text_field( $args['title'] ?? __( 'Live class', 'skillzversity-lms' ) ),
			'description' => sanitize_textarea_field( $args['description'] ?? '' ),
			'start'       => array( 'dateTime' => gmdate( 'Y-m-d\TH:i:s\Z', $starts ?: time() ), 'timeZone' => $tz ),
			'end'         => array( 'dateTime' => gmdate( 'Y-m-d\TH:i:s\Z', ( $starts ?: time() ) + $duration * 60 ), 'timeZone' => $tz ),
			'conferenceData' => array(
				'createRequest' => array(
					'requestId'             => wp_generate_uuid4(),
					'conferenceSolutionKey' => array( 'type' => 'hangoutsMeet' ),
				),
			),
		);
		if ( ! empty( $s['send_invites'] ) && ! empty( $args['host_email'] ) && is_email( $args['host_email'] ) ) {
			$event['attendees'] = array( array( 'email' => sanitize_email( $args['host_email'] ) ) );
		}
		$res = wp_remote_post( 'https://www.googleapis.com/calendar/v3/calendars/primary/events?conferenceDataVersion=1&sendUpdates=' . ( ! empty( $event['attendees'] ) ? 'all' : 'none' ), array(
			'timeout' => 25,
			'headers' => array(
				'Authorization' => 'Bearer ' . $token,
				'Content-Type'  => 'application/json',
			),
			'body' => wp_json_encode( $event ),
		) );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'svr_meet_http', sprintf( __( 'Could not reach Google Calendar: %s', 'skillzversity-lms' ), $res->get_error_message() ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$body = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		$join = is_array( $body ) ? ( $body['hangoutLink'] ?? '' ) : '';
		if ( ( 200 !== $code && 201 !== $code ) || '' === $join ) {
			$detail = is_array( $body ) && isset( $body['error']['message'] ) ? $body['error']['message'] : '';
			return new WP_Error( 'svr_meet_event', sprintf( __( 'Google Calendar could not create the Meet event (HTTP %1$d)%2$s', 'skillzversity-lms' ), $code, $detail ? ': ' . $detail : '' ) );
		}
		return array(
			'platform'  => 'meet',
			'id'        => (string) ( $body['id'] ?? '' ),
			'join_url'  => esc_url_raw( $join ),
			'start_url' => esc_url_raw( $join ),
		);
	}

	// =====================================================================
	// Meeting creation filter (course builder / live lessons)
	// =====================================================================

	/**
	 * @param mixed  $result   Prior filter result (null default).
	 * @param string $platform 'zoom' | 'meet'.
	 * @param array  $args     title, starts_at, duration, description, timezone, host_email.
	 * @return array|WP_Error
	 */
	public static function create_meeting_filter( $result, $platform = '', $args = array() ) {
		if ( null !== $result && false !== $result ) {
			return $result; // Another handler already produced a meeting.
		}
		// Tolerate a single-array call shape: apply_filters(..., $args_with_platform).
		if ( is_array( $platform ) ) {
			$args = $platform;
			$platform = $args['platform'] ?? '';
		}
		$platform = sanitize_key( (string) $platform );
		if ( in_array( $platform, array( 'google_meet', 'google-meet', 'googlemeet' ), true ) ) {
			$platform = 'meet';
		}
		$args = is_array( $args ) ? $args : array();
		if ( 'zoom' === $platform ) {
			if ( class_exists( 'SV_Replica_Core' ) && ! SV_Replica_Core::addon_enabled( 'zoom' ) ) {
				return new WP_Error( 'svr_zoom_disabled', __( 'The Zoom addon is disabled. Enable it under Addons to create Zoom meetings.', 'skillzversity-lms' ) );
			}
			return self::zoom_create_meeting( $args );
		}
		if ( 'meet' === $platform ) {
			if ( class_exists( 'SV_Replica_Core' ) && ! SV_Replica_Core::addon_enabled( 'google_meet' ) ) {
				return new WP_Error( 'svr_meet_disabled', __( 'The Google Meet addon is disabled. Enable it under Addons to create Meet links.', 'skillzversity-lms' ) );
			}
			return self::meet_create_meeting( $args );
		}
		return new WP_Error( 'svr_meeting_platform', __( 'Unknown meeting platform. Use "zoom" or "meet".', 'skillzversity-lms' ) );
	}

	public static function create_meeting( $platform, $args = array() ) {
		return self::create_meeting_filter( null, $platform, $args );
	}
}
