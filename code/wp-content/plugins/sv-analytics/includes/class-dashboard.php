<?php
/**
 * Dashboard widget: ID status + link-outs to GA4 reports (no API credentials).
 *
 * @package Skillzversity\Analytics
 */

namespace Skillzversity\Analytics;

defined( 'ABSPATH' ) || exit;

final class Dashboard {

	public static function init(): void {
		add_action( 'wp_dashboard_setup', array( self::class, 'register' ) );
	}

	public static function register(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		wp_add_dashboard_widget(
			'sv_analytics',
			__( 'Skillzversity Analytics (GA4)', 'sv-analytics' ),
			array( self::class, 'render' )
		);
	}

	public static function render(): void {
		$id = measurement_id();
		if ( '' !== $id ) {
			printf(
				'<p>%s <code>%s</code></p>',
				esc_html__( 'Measurement ID:', 'sv-analytics' ),
				esc_html( $id )
			);
		} else {
			printf(
				'<p><strong>%s</strong> <a href="%s">%s</a></p>',
				esc_html__( 'No valid Measurement ID configured — tracking is off.', 'sv-analytics' ),
				esc_url( admin_url( 'options-general.php?page=sv-analytics' ) ),
				esc_html__( 'Configure it', 'sv-analytics' )
			);
		}

		$on_off = static fn( bool $v ): string => $v ? __( 'On', 'sv-analytics' ) : __( 'Off', 'sv-analytics' );
		?>
		<ul>
			<li><?php echo esc_html( sprintf( /* translators: %s: On/Off */ __( 'Track administrators: %s', 'sv-analytics' ), $on_off( (bool) settings( 'track_admins' ) ) ) ); ?></li>
			<li><?php echo esc_html( sprintf( /* translators: %s: On/Off */ __( 'Outbound clicks: %s', 'sv-analytics' ), $on_off( (bool) settings( 'outbound_tracking' ) ) ) ); ?></li>
			<li><?php echo esc_html( sprintf( /* translators: %s: On/Off */ __( 'File downloads: %s', 'sv-analytics' ), $on_off( (bool) settings( 'download_tracking' ) ) ) ); ?></li>
			<li><?php echo esc_html( sprintf( /* translators: %s: On/Off */ __( 'Purchases: %s', 'sv-analytics' ), $on_off( (bool) settings( 'purchase_tracking' ) ) ) ); ?></li>
			<li><?php echo esc_html( sprintf( /* translators: %s: On/Off */ __( 'Enrollments: %s', 'sv-analytics' ), $on_off( (bool) settings( 'enrollment_tracking' ) ) ) ); ?></li>
		</ul>
		<p>
			<a class="button" href="https://analytics.google.com/analytics/web/" target="_blank" rel="noopener"><?php esc_html_e( 'Open GA4 reports', 'sv-analytics' ); ?></a>
			<a class="button" href="<?php echo esc_url( admin_url( 'options-general.php?page=sv-analytics' ) ); ?>"><?php esc_html_e( 'Settings', 'sv-analytics' ); ?></a>
		</p>
		<p class="description">
			<?php esc_html_e( 'Reports open in Google Analytics (sign in there to pick the Skillzversity property). This plugin stores no analytics data.', 'sv-analytics' ); ?>
		</p>
		<?php
	}
}
