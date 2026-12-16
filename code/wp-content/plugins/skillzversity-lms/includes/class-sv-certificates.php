<?php
/**
 * Certificates: issuance and verification.
 *
 * Behaviour is governed by the unified settings (Settings →
 * Certificate): cert_enable gates issuance, cert_verification gates
 * public verification, cert_verification_page retargets verification
 * links, and the template active at issue time is recorded per
 * certificate so later template switches do not redesign issued
 * certificates.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_Certificates {

	const TEMPLATE_OPTION = 'sv_cert_templates';

	public static function is_enabled() {
		return class_exists( 'SV_Settings' ) ? SV_Settings::bool( 'cert_enable', true ) : true;
	}

	public static function verification_enabled() {
		return class_exists( 'SV_Settings' ) ? SV_Settings::bool( 'cert_verification', true ) : true;
	}

	/** Template recorded for a certificate (falls back to the current setting). */
	public static function template_for( $code ) {
		$map = get_option( self::TEMPLATE_OPTION, array() );
		if ( is_array( $map ) && ! empty( $map[ $code ] ) ) {
			return (string) $map[ $code ];
		}
		return class_exists( 'SV_Settings' ) ? (string) SV_Settings::get( 'cert_template', 'classic' ) : 'classic';
	}

	private static function record_template( $code ) {
		$map = get_option( self::TEMPLATE_OPTION, array() );
		$map = is_array( $map ) ? $map : array();
		$map[ $code ] = class_exists( 'SV_Settings' ) ? (string) SV_Settings::get( 'cert_template', 'classic' ) : 'classic';
		update_option( self::TEMPLATE_OPTION, $map, false );
	}

	public static function generate_code() {
		global $wpdb;
		$table = SV_DB::table( 'certificates' );
		for ( $i = 0; $i < 20; $i++ ) {
			$code = 'SV-' . strtoupper( wp_generate_password( 6, false, false ) );
			$exists = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE cert_code = %s", $code ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( ! $exists ) {
				return $code;
			}
		}
		return 'SV-' . strtoupper( substr( md5( uniqid( '', true ) ), 0, 8 ) );
	}

	/**
	 * Issue a certificate (idempotent per user+course).
	 * @return array{code:string,issued_at:string}|WP_Error
	 */
	public static function issue( $user_id, $course_id ) {
		global $wpdb;
		$table = SV_DB::table( 'certificates' );

		$existing = self::get_for_user_course( $user_id, $course_id );
		if ( $existing ) {
			return array( 'code' => $existing->cert_code, 'issued_at' => $existing->issued_at );
		}

		if ( ! self::is_enabled() ) {
			return new WP_Error( 'sv_cert_disabled', __( 'Certificates are currently disabled.', 'skillzversity-lms' ) );
		}

		$code = self::generate_code();
		$now  = current_time( 'mysql' );
		$ok   = $wpdb->insert( $table, array(
			'user_id'   => (int) $user_id,
			'course_id' => (int) $course_id,
			'cert_code' => $code,
			'issued_at' => $now,
		), array( '%d', '%d', '%s', '%s' ) );

		if ( false === $ok ) {
			return new WP_Error( 'sv_cert_failed', __( 'Could not issue certificate.', 'skillzversity-lms' ) );
		}

		self::record_template( $code );

		// The student email is sent by SV_P2_Notifications on this
		// action (branded template, email_student_certificate toggle).
		do_action( 'sv_certificate_issued', $user_id, $course_id, $code );

		if ( ! class_exists( 'SV_P2_Notifications' ) ) {
			// Fallback when the notifications module is unavailable.
			$user = get_userdata( $user_id );
			if ( $user ) {
				$course = get_post( $course_id );
				wp_mail(
					$user->user_email,
					sprintf( __( 'Your Skillzversity certificate: %s', 'skillzversity-lms' ), $course ? $course->post_title : '' ),
					sprintf(
						/* translators: 1: name, 2: course title, 3: certificate link, 4: code */
						__( "Congratulations %1\$s!\n\nYou completed \"%2\$s\".\nView your certificate: %3\$s\nCertificate code: %4\$s\n\n— Skillzversity", 'skillzversity-lms' ),
						$user->display_name,
						$course ? $course->post_title : '',
						self::url( $code ),
						$code
					)
				);
			}
		}

		return array( 'code' => $code, 'issued_at' => $now );
	}

	public static function get_for_user_course( $user_id, $course_id ) {
		global $wpdb;
		$table = SV_DB::table( 'certificates' );
		return $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM {$table} WHERE user_id = %d AND course_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			(int) $user_id,
			(int) $course_id
		) );
	}

	public static function get_by_code( $code ) {
		global $wpdb;
		$table = SV_DB::table( 'certificates' );
		return $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM {$table} WHERE cert_code = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			sanitize_text_field( $code )
		) );
	}

	public static function list_for_user( $user_id ) {
		global $wpdb;
		$table = SV_DB::table( 'certificates' );
		return $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$table} WHERE user_id = %d ORDER BY issued_at DESC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			(int) $user_id
		) );
	}

	/** Canonical certificate page URL. */
	public static function url( $code ) {
		return home_url( '/certificate/' . rawurlencode( $code ) . '/' );
	}

	/**
	 * Public verification URL: the configured verification page with a
	 * ?code= parameter when one is set, else the canonical page.
	 * QR codes and "verify" links point here.
	 */
	public static function verification_url( $code ) {
		if ( class_exists( 'SV_Settings' ) ) {
			$page = (int) SV_Settings::get( 'cert_verification_page', 0 );
			if ( $page ) {
				$permalink = get_permalink( $page );
				if ( $permalink ) {
					return add_query_arg( 'code', $code, $permalink );
				}
			}
		}
		return self::url( $code );
	}
}
