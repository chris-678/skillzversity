<?php
/**
 * Analytics Pro storage: custom tables, aggregation and retention crons.
 *
 * @package Skillzversity\Analytics
 */

namespace Skillzversity\Analytics\Pro;

defined( 'ABSPATH' ) || exit;

final class Schema {

	const DB_VERSION_OPTION = 'sv_analytics_pro_db_version';
	const DB_VERSION        = '2';

	public static function events_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'sv_analytics_events';
	}

	public static function sessions_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'sv_analytics_sessions';
	}

	public static function daily_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'sv_analytics_daily';
	}

	public static function geo_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'sv_analytics_geo';
	}

	public static function init(): void {
		add_action( 'sv_analytics_pro_aggregate', array( self::class, 'aggregate' ) );
		add_action( 'sv_analytics_pro_cleanup', array( self::class, 'cleanup' ) );
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset  = $wpdb->get_charset_collate();
		$events   = self::events_table();
		$sessions = self::sessions_table();
		$daily    = self::daily_table();

		dbDelta( "CREATE TABLE {$events} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			session_id VARCHAR(64) NOT NULL DEFAULT '',
			visitor_id VARCHAR(64) NOT NULL DEFAULT '',
			user_id BIGINT UNSIGNED NULL,
			event_type VARCHAR(40) NOT NULL,
			page_url VARCHAR(512) NOT NULL DEFAULT '',
			page_title VARCHAR(255) NOT NULL DEFAULT '',
			referrer VARCHAR(512) NOT NULL DEFAULT '',
			utm_source VARCHAR(100) NOT NULL DEFAULT '',
			utm_medium VARCHAR(100) NOT NULL DEFAULT '',
			utm_campaign VARCHAR(150) NOT NULL DEFAULT '',
			device VARCHAR(20) NOT NULL DEFAULT '',
			browser VARCHAR(40) NOT NULL DEFAULT '',
			os VARCHAR(40) NOT NULL DEFAULT '',
			country VARCHAR(2) NOT NULL DEFAULT '',
			region VARCHAR(80) NOT NULL DEFAULT '',
			city VARCHAR(80) NOT NULL DEFAULT '',
			props LONGTEXT NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			KEY created_at (created_at),
			KEY event_created (event_type, created_at),
			KEY session_id (session_id),
			KEY user_created (user_id, created_at)
		) {$charset};" );

		dbDelta( "CREATE TABLE {$sessions} (
			session_id VARCHAR(64) NOT NULL,
			visitor_id VARCHAR(64) NOT NULL DEFAULT '',
			user_id BIGINT UNSIGNED NULL,
			first_seen DATETIME NOT NULL,
			last_seen DATETIME NOT NULL,
			pageviews INT UNSIGNED NOT NULL DEFAULT 0,
			events INT UNSIGNED NOT NULL DEFAULT 0,
			entry_url VARCHAR(512) NOT NULL DEFAULT '',
			exit_url VARCHAR(512) NOT NULL DEFAULT '',
			utm_source VARCHAR(100) NOT NULL DEFAULT '',
			utm_medium VARCHAR(100) NOT NULL DEFAULT '',
			utm_campaign VARCHAR(150) NOT NULL DEFAULT '',
			device VARCHAR(20) NOT NULL DEFAULT '',
			country VARCHAR(2) NOT NULL DEFAULT '',
			region VARCHAR(80) NOT NULL DEFAULT '',
			city VARCHAR(80) NOT NULL DEFAULT '',
			PRIMARY KEY (session_id),
			KEY last_seen (last_seen),
			KEY first_seen (first_seen),
			KEY visitor_id (visitor_id)
		) {$charset};" );

		dbDelta( "CREATE TABLE {$daily} (
			date DATE NOT NULL,
			pageviews INT UNSIGNED NOT NULL DEFAULT 0,
			sessions INT UNSIGNED NOT NULL DEFAULT 0,
			users INT UNSIGNED NOT NULL DEFAULT 0,
			new_users INT UNSIGNED NOT NULL DEFAULT 0,
			purchases INT UNSIGNED NOT NULL DEFAULT 0,
			revenue DECIMAL(12,2) NOT NULL DEFAULT 0,
			enrollments INT UNSIGNED NOT NULL DEFAULT 0,
			lessons_completed INT UNSIGNED NOT NULL DEFAULT 0,
			certificates INT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY (date)
		) {$charset};" );

		$geo = self::geo_table();
		dbDelta( "CREATE TABLE {$geo} (
			ip_start VARBINARY(16) NOT NULL,
			ip_end VARBINARY(16) NOT NULL,
			country VARCHAR(2) NOT NULL DEFAULT '',
			region VARCHAR(80) NOT NULL DEFAULT '',
			city VARCHAR(80) NOT NULL DEFAULT '',
			KEY ip_start (ip_start)
		) {$charset};" );

		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );

		if ( ! wp_next_scheduled( 'sv_analytics_pro_aggregate' ) ) {
			wp_schedule_event( time() + 300, 'hourly', 'sv_analytics_pro_aggregate' );
		}
		if ( ! wp_next_scheduled( 'sv_analytics_pro_cleanup' ) ) {
			wp_schedule_event( time() + 3600, 'daily', 'sv_analytics_pro_cleanup' );
		}
	}

	public static function unschedule(): void {
		wp_clear_scheduled_hook( 'sv_analytics_pro_aggregate' );
		wp_clear_scheduled_hook( 'sv_analytics_pro_cleanup' );
	}

	/** Recompute daily aggregates for today and yesterday (site timezone). */
	public static function aggregate(): void {
		global $wpdb;
		$events   = self::events_table();
		$sessions = self::sessions_table();
		$daily    = self::daily_table();
		$tz       = wp_timezone();

		foreach ( array( 0, 1 ) as $days_ago ) {
			$day   = new \DateTimeImmutable( 'today', $tz );
			if ( $days_ago > 0 ) {
				$day = $day->modify( '-' . $days_ago . ' days' );
			}
			$start = $day->format( 'Y-m-d 00:00:00' );
			$end   = $day->modify( '+1 day' )->format( 'Y-m-d 00:00:00' );
			$date  = $day->format( 'Y-m-d' );

			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names are internal.
			$pageviews = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$events} WHERE event_type='pageview' AND created_at >= %s AND created_at < %s", $start, $end ) );
			$sess      = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$sessions} WHERE first_seen >= %s AND first_seen < %s", $start, $end ) );
			$users     = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT visitor_id) FROM {$sessions} WHERE first_seen >= %s AND first_seen < %s AND visitor_id <> ''", $start, $end ) );
			$new_users = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM (SELECT visitor_id, MIN(first_seen) AS f FROM {$sessions} WHERE visitor_id <> '' GROUP BY visitor_id) t WHERE t.f >= %s AND t.f < %s", $start, $end ) );
			$purchases = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$events} WHERE event_type='purchase' AND created_at >= %s AND created_at < %s", $start, $end ) );
			$revenue   = (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(CAST(JSON_UNQUOTE(JSON_EXTRACT(props,'$.total')) AS DECIMAL(12,2))),0) FROM {$events} WHERE event_type='purchase' AND created_at >= %s AND created_at < %s", $start, $end ) );
			$enroll    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$events} WHERE event_type='enrollment' AND created_at >= %s AND created_at < %s", $start, $end ) );
			$lessons   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$events} WHERE event_type='lesson_completed' AND created_at >= %s AND created_at < %s", $start, $end ) );
			$certs     = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$events} WHERE event_type='certificate_issued' AND created_at >= %s AND created_at < %s", $start, $end ) );
			// phpcs:enable

			$wpdb->replace(
				$daily,
				array(
					'date'              => $date,
					'pageviews'         => $pageviews,
					'sessions'          => $sess,
					'users'             => $users,
					'new_users'         => $new_users,
					'purchases'         => $purchases,
					'revenue'           => $revenue,
					'enrollments'       => $enroll,
					'lessons_completed' => $lessons,
					'certificates'      => $certs,
				),
				array( '%s', '%d', '%d', '%d', '%d', '%d', '%f', '%d', '%d', '%d' )
			);
		}
	}

	/** Delete raw events/sessions older than the retention setting. */
	public static function cleanup(): void {
		global $wpdb;
		$months = max( 1, (int) \Skillzversity\Analytics\settings( 'retention_months' ) );
		$cutoff = gmdate( 'Y-m-d H:i:s', strtotime( '-' . $months . ' months' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names are internal.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::events_table() . ' WHERE created_at < %s', $cutoff ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::sessions_table() . ' WHERE last_seen < %s', $cutoff ) );
		// phpcs:enable
	}

	/** Insert one event row. Used by ingest and server-side events. */
	public static function insert_event( array $e ): void {
		global $wpdb;
		$wpdb->insert(
			self::events_table(),
			array(
				'session_id'   => substr( (string) ( $e['session_id'] ?? '' ), 0, 64 ),
				'visitor_id'   => substr( (string) ( $e['visitor_id'] ?? '' ), 0, 64 ),
				'user_id'      => ! empty( $e['user_id'] ) ? (int) $e['user_id'] : null,
				'event_type'   => substr( (string) ( $e['event_type'] ?? '' ), 0, 40 ),
				'page_url'     => substr( (string) ( $e['page_url'] ?? '' ), 0, 512 ),
				'page_title'   => substr( (string) ( $e['page_title'] ?? '' ), 0, 255 ),
				'referrer'     => substr( (string) ( $e['referrer'] ?? '' ), 0, 512 ),
				'utm_source'   => substr( (string) ( $e['utm_source'] ?? '' ), 0, 100 ),
				'utm_medium'   => substr( (string) ( $e['utm_medium'] ?? '' ), 0, 100 ),
				'utm_campaign' => substr( (string) ( $e['utm_campaign'] ?? '' ), 0, 150 ),
				'device'       => substr( (string) ( $e['device'] ?? '' ), 0, 20 ),
				'browser'      => substr( (string) ( $e['browser'] ?? '' ), 0, 40 ),
				'os'           => substr( (string) ( $e['os'] ?? '' ), 0, 40 ),
				'country'      => substr( (string) ( $e['country'] ?? '' ), 0, 2 ),
				'region'       => substr( (string) ( $e['region'] ?? '' ), 0, 80 ),
				'city'         => substr( (string) ( $e['city'] ?? '' ), 0, 80 ),
				'props'        => isset( $e['props'] ) ? wp_json_encode( $e['props'] ) : null,
				'created_at'   => current_time( 'mysql' ),
			),
			array( '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
	}
}
