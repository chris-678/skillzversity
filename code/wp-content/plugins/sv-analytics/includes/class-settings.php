<?php
/**
 * Settings screen (Settings > Skillzversity Analytics) via the Settings API.
 *
 * @package Skillzversity\Analytics
 */

namespace Skillzversity\Analytics;

defined( 'ABSPATH' ) || exit;

final class Settings {

	public static function init(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_init', array( self::class, 'register' ) );
	}

	public static function menu(): void {
		add_options_page(
			__( 'Skillzversity Analytics', 'sv-analytics' ),
			__( 'Skillzversity Analytics', 'sv-analytics' ),
			'manage_options',
			'sv-analytics',
			array( self::class, 'render_page' )
		);
	}

	public static function register(): void {
		register_setting(
			'sv_analytics',
			OPTION_KEY,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( self::class, 'sanitize' ),
				'default'           => defaults(),
			)
		);

		add_settings_section( 'sv_analytics_main', __( 'Google Analytics 4', 'sv-analytics' ), array( self::class, 'section_intro' ), 'sv-analytics' );
		add_settings_section( 'sv_analytics_events', __( 'Events', 'sv-analytics' ), '__return_false', 'sv-analytics' );
		add_settings_section( 'sv_analytics_pro', __( 'Analytics Pro (first-party)', 'sv-analytics' ), array( self::class, 'section_pro_intro' ), 'sv-analytics' );

		$fields = array(
			'measurement_id'      => array( 'sv_analytics_main', __( 'GA4 Measurement ID', 'sv-analytics' ), 'text', __( 'Format: G-XXXXXXXXXX. Clear it to disable tracking entirely.', 'sv-analytics' ) ),
			'track_admins'        => array( 'sv_analytics_main', __( 'Track administrators', 'sv-analytics' ), 'checkbox', __( 'Off by default, so your own visits do not skew reports.', 'sv-analytics' ) ),
			'outbound_tracking'   => array( 'sv_analytics_events', __( 'Track outbound link clicks (outbound_click)', 'sv-analytics' ), 'checkbox', '' ),
			'download_tracking'   => array( 'sv_analytics_events', __( 'Track file downloads (file_download)', 'sv-analytics' ), 'checkbox', '' ),
			'purchase_tracking'   => array( 'sv_analytics_events', __( 'Track WooCommerce purchases (purchase)', 'sv-analytics' ), 'checkbox', '' ),
			'enrollment_tracking' => array( 'sv_analytics_events', __( 'Track LMS enrollments (?sv_enrolled=…)', 'sv-analytics' ), 'checkbox', '' ),
			'fp_enabled'          => array( 'sv_analytics_pro', __( 'Enable first-party tracking (Analytics Pro)', 'sv-analytics' ), 'checkbox', __( 'Stores pageviews, sessions and LMS/Woo events in your own database. Reports: Analytics Pro menu.', 'sv-analytics' ) ),
			'ga4_dual'            => array( 'sv_analytics_pro', __( 'Keep GA4 dual-tracking', 'sv-analytics' ), 'checkbox', __( 'On: GA4 and Analytics Pro run together. Off: first-party only.', 'sv-analytics' ) ),
			'retention_months'    => array( 'sv_analytics_pro', __( 'Raw event retention (months)', 'sv-analytics' ), 'number', __( 'Older raw events and sessions are deleted daily. Daily aggregates are kept.', 'sv-analytics' ) ),
			'exclude_roles'       => array( 'sv_analytics_pro', __( 'Exclude roles (comma-separated)', 'sv-analytics' ), 'text', __( 'Example: editor, shop_manager. Administrators follow the Track administrators setting.', 'sv-analytics' ) ),
			'exclude_ips'         => array( 'sv_analytics_pro', __( 'Exclude IPs (comma-separated)', 'sv-analytics' ), 'text', __( 'Full or anonymized (last octet 0) addresses.', 'sv-analytics' ) ),
		);

		foreach ( $fields as $key => $f ) {
			add_settings_field(
				$key,
				$f[1],
				array( self::class, 'render_field' ),
				'sv-analytics',
				$f[0],
				array( 'key' => $key, 'type' => $f[2], 'help' => $f[3], 'label_for' => 'sv_analytics_' . $key )
			);
		}
	}

	public static function section_intro(): void {
		printf(
			'<p>%s</p>',
			esc_html__( 'GA4 anonymizes IP addresses by default; this plugin also sets anonymize_ip in the gtag config.', 'sv-analytics' )
		);
	}

	public static function section_pro_intro(): void {
		printf(
			'<p>%s</p>',
			esc_html__( 'Analytics Pro stores first-party data in your own database (IPs anonymized before storage, no external calls). It respects the sv_consent cookie and Do-Not-Track. Reports live under the Analytics Pro menu.', 'sv-analytics' )
		);
	}

	/**
	 * @param mixed $input Raw input.
	 * @return array<string,mixed>
	 */
	public static function sanitize( mixed $input ): array {
		$input = is_array( $input ) ? $input : array();
		$out   = defaults();

		$id = isset( $input['measurement_id'] ) ? strtoupper( sanitize_text_field( wp_unslash( $input['measurement_id'] ) ) ) : '';
		if ( '' !== $id && 1 !== preg_match( '/^G-[A-Z0-9]+$/', $id ) ) {
			add_settings_error( OPTION_KEY, 'sv_analytics_bad_id', __( 'Measurement ID must look like G-XXXXXXXXXX; the previous value was kept.', 'sv-analytics' ) );
			$id = (string) settings( 'measurement_id' );
		}
		$out['measurement_id'] = $id;

		foreach ( array( 'track_admins', 'outbound_tracking', 'download_tracking', 'purchase_tracking', 'enrollment_tracking', 'fp_enabled', 'ga4_dual' ) as $k ) {
			$out[ $k ] = empty( $input[ $k ] ) ? 0 : 1;
		}
		$out['retention_months'] = isset( $input['retention_months'] ) ? max( 1, min( 60, absint( $input['retention_months'] ) ) ) : 13;
		$out['exclude_roles']    = isset( $input['exclude_roles'] ) ? sanitize_text_field( wp_unslash( $input['exclude_roles'] ) ) : '';
		$out['exclude_ips']      = isset( $input['exclude_ips'] ) ? sanitize_text_field( wp_unslash( $input['exclude_ips'] ) ) : '';
		return $out;
	}

	/** @param array{key:string,type:string,help:string} $args Field args. */
	public static function render_field( array $args ): void {
		$key   = $args['key'];
		$value = settings( $key );
		$id    = 'sv_analytics_' . $key;
		$name  = OPTION_KEY . '[' . $key . ']';

		if ( 'checkbox' === $args['type'] ) {
			printf( '<input type="checkbox" id="%s" name="%s" value="1" %s />', esc_attr( $id ), esc_attr( $name ), checked( 1, (int) $value, false ) );
		} elseif ( 'number' === $args['type'] ) {
			printf( '<input type="number" id="%s" name="%s" value="%s" class="small-text" min="1" max="60" />', esc_attr( $id ), esc_attr( $name ), esc_attr( (string) $value ) );
		} else {
			$placeholder = 'measurement_id' === $key ? 'G-XXXXXXXXXX' : '';
			printf( '<input type="text" id="%s" name="%s" value="%s" class="regular-text code" placeholder="%s" />', esc_attr( $id ), esc_attr( $name ), esc_attr( (string) $value ), esc_attr( $placeholder ) );
		}
		if ( '' !== $args['help'] ) {
			printf( '<p class="description">%s</p>', esc_html( $args['help'] ) );
		}
	}

	public static function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'sv-analytics' ) );
		}
		$id = measurement_id();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Skillzversity Analytics', 'sv-analytics' ); ?></h1>
			<p>
				<?php
				if ( '' !== $id ) {
					printf(
						/* translators: %s: GA4 measurement ID */
						esc_html__( 'Status: tracking is configured with %s.', 'sv-analytics' ),
						'<code>' . esc_html( $id ) . '</code>'
					);
				} else {
					esc_html_e( 'Status: no valid Measurement ID — tracking is off.', 'sv-analytics' );
				}
				?>
				<a href="https://analytics.google.com/" target="_blank" rel="noopener"><?php esc_html_e( 'Open Google Analytics', 'sv-analytics' ); ?></a>
			</p>
			<form method="post" action="options.php">
				<?php
				settings_fields( 'sv_analytics' ); // Includes nonce + capability handling by core.
				do_settings_sections( 'sv-analytics' );
				submit_button();
				?>
			</form>
			<p class="description">
				<?php esc_html_e( 'Consent: if a visitor has a sv_consent cookie that is not "1", gtag is not loaded. Developers can override with the sv_analytics_load filter.', 'sv-analytics' ); ?>
			</p>
		</div>
		<?php
	}
}
