<?php
/**
 * Analytics Pro demographics: OPTIONAL self-reported student profile fields.
 * Anonymous visitors' age/gender are never inferred. Reports only cover
 * registered students who chose to share, and always show coverage (n of Y).
 *
 * @package Skillzversity\Analytics
 */

namespace Skillzversity\Analytics\Pro;

defined( 'ABSPATH' ) || exit;

final class Demographics {

	const META_DOB    = 'sv_dob';
	const META_GENDER = 'sv_gender';

	public static function init(): void {
		add_action( 'show_user_profile', array( self::class, 'profile_fields' ) );
		add_action( 'edit_user_profile', array( self::class, 'profile_fields' ) );
		add_action( 'personal_options_update', array( self::class, 'save_profile' ) );
		add_action( 'edit_user_profile_update', array( self::class, 'save_profile' ) );
		add_action( 'register_form', array( self::class, 'register_fields' ) );
		add_action( 'user_register', array( self::class, 'save_from_request' ), 20, 1 );
		add_action( 'sv_registered', array( self::class, 'save_from_request' ), 20, 1 );
		add_filter( 'do_shortcode_tag', array( self::class, 'inject_lms_fields' ), 10, 2 );
	}

	/** @return string[] */
	public static function gender_options(): array {
		return array( 'female', 'male', 'non_binary', 'prefer_not_to_say' );
	}

	private static function fields_html( string $dob, string $gender ): string {
		$out  = '<p class="sv-demo-fields"><label for="sv-dob">' . esc_html__( 'Date of birth (optional)', 'sv-analytics' ) . '</label><br />';
		$out .= '<input type="date" id="sv-dob" name="sv_dob" value="' . esc_attr( $dob ) . '" max="' . esc_attr( gmdate( 'Y-m-d' ) ) . '" /></p>';
		$out .= '<p class="sv-demo-fields"><label for="sv-gender">' . esc_html__( 'Gender (optional)', 'sv-analytics' ) . '</label><br />';
		$out .= '<select id="sv-gender" name="sv_gender"><option value="">' . esc_html__( 'Select…', 'sv-analytics' ) . '</option>';
		$labels = array(
			'female'            => __( 'Female', 'sv-analytics' ),
			'male'              => __( 'Male', 'sv-analytics' ),
			'non_binary'        => __( 'Non-binary', 'sv-analytics' ),
			'prefer_not_to_say' => __( 'Prefer not to say', 'sv-analytics' ),
		);
		foreach ( $labels as $value => $label ) {
			$out .= '<option value="' . esc_attr( $value ) . '"' . selected( $gender, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		$out .= '</select></p>';
		$out .= '<p class="description">' . esc_html__( 'Optional. Shared only as anonymous age-band/gender statistics that help us serve students better. Never sold, never shown publicly.', 'sv-analytics' ) . '</p>';
		return $out;
	}

	public static function register_fields(): void {
		echo self::fields_html( '', '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built with escaped values.
	}

	/** Append optional fields to the LMS registration shortcode output. */
	public static function inject_lms_fields( string $output, string $tag ): string {
		if ( 'sv_register_form' !== $tag || false === strpos( $output, '</form>' ) ) {
			return $output;
		}
		return str_replace( '</form>', self::fields_html( '', '' ) . '</form>', $output );
	}

	public static function profile_fields( \WP_User $user ): void {
		echo '<h2>' . esc_html__( 'About you (optional)', 'sv-analytics' ) . '</h2>';
		echo self::fields_html( (string) get_user_meta( $user->ID, self::META_DOB, true ), (string) get_user_meta( $user->ID, self::META_GENDER, true ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built with escaped values.
	}

	public static function save_profile( int $user_id ): void {
		if ( ! current_user_can( 'edit_user', $user_id ) ) {
			return;
		}
		self::store( $user_id );
	}

	public static function save_from_request( int $user_id ): void {
		// The registration handlers (core/LMS) already verified their nonces
		// before user_register / sv_registered fire; we only read our fields.
		self::store( $user_id );
	}

	private static function store( int $user_id ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified by the calling form handler.
		if ( isset( $_POST['sv_dob'] ) ) {
			$dob = sanitize_text_field( wp_unslash( $_POST['sv_dob'] ) );
			if ( '' === $dob ) {
				delete_user_meta( $user_id, self::META_DOB );
			} elseif ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $dob ) && strtotime( $dob ) < time() ) {
				update_user_meta( $user_id, self::META_DOB, $dob );
			}
		}
		if ( isset( $_POST['sv_gender'] ) ) {
			$gender = sanitize_key( wp_unslash( $_POST['sv_gender'] ) );
			if ( '' === $gender ) {
				delete_user_meta( $user_id, self::META_GENDER );
			} elseif ( in_array( $gender, self::gender_options(), true ) ) {
				update_user_meta( $user_id, self::META_GENDER, $gender );
			}
		}
		// phpcs:enable
	}

	public static function age_band( string $dob ): string {
		$age = (int) floor( ( time() - strtotime( $dob ) ) / ( 365.25 * DAY_IN_SECONDS ) );
		if ( $age < 18 ) {
			return 'Under 18';
		}
		if ( $age < 25 ) {
			return '18–24';
		}
		if ( $age < 35 ) {
			return '25–34';
		}
		if ( $age < 45 ) {
			return '35–44';
		}
		if ( $age < 55 ) {
			return '45–54';
		}
		if ( $age < 65 ) {
			return '55–64';
		}
		return '65+';
	}

	/**
	 * Self-reported demographics among enrolled students.
	 *
	 * @return array{total_students:int,with_dob:int,with_gender:int,age_bands:array<string,int>,genders:array<string,int>}
	 */
	public static function report(): array {
		global $wpdb;
		$enroll = $wpdb->prefix . 'sv_enrollments';
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names are internal.
		$student_ids = array();
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $enroll ) ) ) {
			$student_ids = array_map( 'intval', (array) $wpdb->get_col( "SELECT DISTINCT user_id FROM {$enroll}" ) );
		}
		// phpcs:enable
		$out = array(
			'total_students' => count( $student_ids ),
			'with_dob'       => 0,
			'with_gender'    => 0,
			'age_bands'      => array(),
			'genders'        => array(),
		);
		foreach ( $student_ids as $uid ) {
			$dob = (string) get_user_meta( $uid, self::META_DOB, true );
			if ( '' !== $dob ) {
				$out['with_dob']++;
				$band                          = self::age_band( $dob );
				$out['age_bands'][ $band ]     = ( $out['age_bands'][ $band ] ?? 0 ) + 1;
			}
			$gender = (string) get_user_meta( $uid, self::META_GENDER, true );
			if ( '' !== $gender && 'prefer_not_to_say' !== $gender ) {
				$out['with_gender']++;
				$out['genders'][ $gender ] = ( $out['genders'][ $gender ] ?? 0 ) + 1;
			}
		}
		return $out;
	}
}
