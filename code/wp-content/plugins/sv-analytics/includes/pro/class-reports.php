<?php
/**
 * Analytics Pro report queries. Reads aggregate/session tables where
 * possible; event table only for breakdowns the aggregates cannot answer.
 *
 * @package Skillzversity\Analytics
 */

namespace Skillzversity\Analytics\Pro;

defined( 'ABSPATH' ) || exit;

final class Reports {

	/** @return array{start:string,end:string,prev_start:string,prev_end:string,label:string} */
	public static function range(): array {
		$tz = wp_timezone();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only report filters.
		$days = isset( $_GET['days'] ) ? absint( $_GET['days'] ) : 28;
		$from = isset( $_GET['from'] ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : '';
		$to   = isset( $_GET['to'] ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : '';
		// phpcs:enable
		$today = new \DateTimeImmutable( 'today', $tz );
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to ) && $from <= $to ) {
			$start = new \DateTimeImmutable( $from, $tz );
			$end   = ( new \DateTimeImmutable( $to, $tz ) )->modify( '+1 day' );
			$label = $from . ' to ' . $to;
		} else {
			$days  = in_array( $days, array( 7, 28, 90 ), true ) ? $days : 28;
			$end   = $today->modify( '+1 day' );
			$start = $today->modify( '-' . ( $days - 1 ) . ' days' );
			$label = 'Last ' . $days . ' days';
		}
		$span       = $start->diff( $end )->days ?: 1;
		$prev_end   = $start;
		$prev_start = $start->modify( '-' . $span . ' days' );
		return array(
			'start'      => $start->format( 'Y-m-d 00:00:00' ),
			'end'        => $end->format( 'Y-m-d 00:00:00' ),
			'prev_start' => $prev_start->format( 'Y-m-d 00:00:00' ),
			'prev_end'   => $prev_end->format( 'Y-m-d 00:00:00' ),
			'label'      => $label,
		);
	}

	/** Overview totals for a window, from the daily aggregate table. */
	public static function totals( string $start, string $end ): array {
		global $wpdb;
		$daily = Schema::daily_table();
		$sdate = substr( $start, 0, 10 );
		$edate = substr( $end, 0, 10 );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is internal.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COALESCE(SUM(pageviews),0) pv, COALESCE(SUM(sessions),0) sess, COALESCE(SUM(users),0) users, COALESCE(SUM(new_users),0) new_users, COALESCE(SUM(purchases),0) purchases, COALESCE(SUM(revenue),0) revenue, COALESCE(SUM(enrollments),0) enrollments, COALESCE(SUM(lessons_completed),0) lessons, COALESCE(SUM(certificates),0) certs FROM {$daily} WHERE date >= %s AND date < %s",
				$sdate,
				$edate
			),
			ARRAY_A
		);
		// phpcs:enable
		$row = array_map( 'floatval', (array) $row );
		// Today's partial data may not be aggregated yet; blend live counts for today.
		$today = current_time( 'Y-m-d' );
		if ( $sdate <= $today && $today < $edate ) {
			$live = self::live_day( $today );
			foreach ( $live as $k => $v ) {
				$row[ $k ] = ( $row[ $k ] ?? 0 ) + $v - self::daily_day_value( $today, $k );
			}
		}
		$row['conversion_rate'] = $row['sess'] > 0 ? round( $row['purchases'] / $row['sess'] * 100, 2 ) : 0.0;
		return $row;
	}

	private static function daily_day_value( string $date, string $key ): float {
		global $wpdb;
		$map = array( 'pv' => 'pageviews', 'sess' => 'sessions', 'users' => 'users', 'new_users' => 'new_users', 'purchases' => 'purchases', 'revenue' => 'revenue', 'enrollments' => 'enrollments', 'lessons' => 'lessons_completed', 'certs' => 'certificates' );
		if ( ! isset( $map[ $key ] ) ) {
			return 0.0;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column are internal allowlist values.
		return (float) $wpdb->get_var( $wpdb->prepare( 'SELECT ' . $map[ $key ] . ' FROM ' . Schema::daily_table() . ' WHERE date = %s', $date ) );
	}

	private static function live_day( string $date ): array {
		global $wpdb;
		$events   = Schema::events_table();
		$sessions = Schema::sessions_table();
		$start    = $date . ' 00:00:00';
		$end      = gmdate( 'Y-m-d 00:00:00', strtotime( $date . ' +1 day' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names are internal.
		return array(
			'pv'          => (float) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$events} WHERE event_type='pageview' AND created_at >= %s AND created_at < %s", $start, $end ) ),
			'sess'        => (float) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$sessions} WHERE first_seen >= %s AND first_seen < %s", $start, $end ) ),
			'users'       => (float) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT visitor_id) FROM {$sessions} WHERE first_seen >= %s AND first_seen < %s AND visitor_id <> ''", $start, $end ) ),
			'new_users'   => 0.0,
			'purchases'   => (float) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$events} WHERE event_type='purchase' AND created_at >= %s AND created_at < %s", $start, $end ) ),
			'revenue'     => (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(CAST(JSON_UNQUOTE(JSON_EXTRACT(props,'$.total')) AS DECIMAL(12,2))),0) FROM {$events} WHERE event_type='purchase' AND created_at >= %s AND created_at < %s", $start, $end ) ),
			'enrollments' => (float) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$events} WHERE event_type='enrollment' AND created_at >= %s AND created_at < %s", $start, $end ) ),
			'lessons'     => (float) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$events} WHERE event_type='lesson_completed' AND created_at >= %s AND created_at < %s", $start, $end ) ),
			'certs'       => (float) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$events} WHERE event_type='certificate_issued' AND created_at >= %s AND created_at < %s", $start, $end ) ),
		);
		// phpcs:enable
	}

	/** Daily series for charts. @return array<int,array{date:string,pageviews:int,sessions:int,users:int,revenue:float,enrollments:int}> */
	public static function series( string $start, string $end ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is internal.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT date, pageviews, sessions, users, revenue, enrollments, lessons_completed FROM ' . Schema::daily_table() . ' WHERE date >= %s AND date < %s ORDER BY date ASC', substr( $start, 0, 10 ), substr( $end, 0, 10 ) ), ARRAY_A );
		return (array) $rows;
	}

	public static function top_pages( string $start, string $end, int $limit = 20 ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is internal.
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT page_url, page_title, COUNT(*) views, COUNT(DISTINCT session_id) sessions FROM ' . Schema::events_table() . " WHERE event_type='pageview' AND created_at >= %s AND created_at < %s GROUP BY page_url, page_title ORDER BY views DESC LIMIT %d", $start, $end, $limit ), ARRAY_A );
	}

	public static function sources( string $start, string $end ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is internal.
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT utm_source, utm_medium, utm_campaign, COUNT(*) sessions, SUM(pageviews) pageviews FROM ' . Schema::sessions_table() . ' WHERE first_seen >= %s AND first_seen < %s GROUP BY utm_source, utm_medium, utm_campaign ORDER BY sessions DESC LIMIT 30', $start, $end ), ARRAY_A );
	}

	public static function referrers( string $start, string $end ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is internal.
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT referrer, COUNT(*) views FROM " . Schema::events_table() . " WHERE event_type='pageview' AND referrer <> '' AND created_at >= %s AND created_at < %s GROUP BY referrer ORDER BY views DESC LIMIT 30", $start, $end ), ARRAY_A );
	}

	public static function devices( string $start, string $end ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is internal.
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT device, COUNT(*) sessions FROM ' . Schema::sessions_table() . ' WHERE first_seen >= %s AND first_seen < %s GROUP BY device ORDER BY sessions DESC', $start, $end ), ARRAY_A );
	}

	public static function countries( string $start, string $end ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is internal.
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT country, COUNT(*) sessions FROM " . Schema::sessions_table() . " WHERE first_seen >= %s AND first_seen < %s AND country <> '' GROUP BY country ORDER BY sessions DESC LIMIT 20", $start, $end ), ARRAY_A );
	}

	/** Funnel counts. Session-based for view/checkout; user-based after purchase. */
	public static function funnel( string $start, string $end ): array {
		global $wpdb;
		$e = Schema::events_table();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is internal.
		$steps = array(
			'Course view'      => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT session_id) FROM {$e} WHERE event_type='course_view' AND created_at >= %s AND created_at < %s", $start, $end ) ),
			'Checkout start'   => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT session_id) FROM {$e} WHERE event_type='checkout_start' AND created_at >= %s AND created_at < %s", $start, $end ) ),
			'Purchase'         => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$e} WHERE event_type='purchase' AND created_at >= %s AND created_at < %s", $start, $end ) ),
			'Enrollment'       => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$e} WHERE event_type='enrollment' AND created_at >= %s AND created_at < %s", $start, $end ) ),
			'First lesson'     => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM (SELECT user_id, JSON_UNQUOTE(JSON_EXTRACT(props,'$.course_id')) cid, MIN(created_at) f FROM {$e} WHERE event_type='lesson_completed' AND user_id IS NOT NULL GROUP BY user_id, cid) t WHERE t.f >= %s AND t.f < %s", $start, $end ) ),
			'Certificate'      => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$e} WHERE event_type='certificate_issued' AND created_at >= %s AND created_at < %s", $start, $end ) ),
		);
		// phpcs:enable
		return $steps;
	}

	public static function course_funnel( string $start, string $end ): array {
		global $wpdb;
		$e = Schema::events_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is internal.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT JSON_UNQUOTE(JSON_EXTRACT(props,'$.course_id')) course_id, SUM(event_type='course_view') views, SUM(event_type='enrollment') enrollments, SUM(event_type='lesson_completed') lessons, SUM(event_type='certificate_issued') certs FROM {$e} WHERE event_type IN ('course_view','enrollment','lesson_completed','certificate_issued') AND created_at >= %s AND created_at < %s GROUP BY course_id ORDER BY views DESC LIMIT 30", $start, $end ), ARRAY_A );
		$rows = (array) $rows;
		foreach ( $rows as &$r ) {
			$r['course_name'] = get_the_title( (int) $r['course_id'] ) ?: ( 'Course #' . $r['course_id'] );
		}
		unset( $r );
		return $rows;
	}

	public static function revenue_breakdown( string $start, string $end ): array {
		global $wpdb;
		$e = Schema::events_table();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is internal.
		$by_currency = (array) $wpdb->get_results( $wpdb->prepare( "SELECT JSON_UNQUOTE(JSON_EXTRACT(props,'$.currency')) currency, COUNT(*) orders, SUM(CAST(JSON_UNQUOTE(JSON_EXTRACT(props,'$.total')) AS DECIMAL(12,2))) revenue FROM {$e} WHERE event_type='purchase' AND created_at >= %s AND created_at < %s GROUP BY currency ORDER BY revenue DESC", $start, $end ), ARRAY_A );
		$by_gateway  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT JSON_UNQUOTE(JSON_EXTRACT(props,'$.gateway')) gateway, COUNT(*) orders, SUM(CAST(JSON_UNQUOTE(JSON_EXTRACT(props,'$.total')) AS DECIMAL(12,2))) revenue FROM {$e} WHERE event_type='purchase' AND created_at >= %s AND created_at < %s GROUP BY gateway ORDER BY revenue DESC", $start, $end ), ARRAY_A );
		$refunds     = (array) $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) n, COALESCE(SUM(CAST(JSON_UNQUOTE(JSON_EXTRACT(props,'$.amount')) AS DECIMAL(12,2))),0) amount FROM {$e} WHERE event_type='refund' AND created_at >= %s AND created_at < %s", $start, $end ), ARRAY_A );
		// phpcs:enable
		return array( 'currency' => $by_currency, 'gateway' => $by_gateway, 'refunds' => $refunds );
	}

	/** Learning report from LMS tables (read-only) + events. */
	public static function learning( string $start, string $end ): array {
		global $wpdb;
		$enroll   = $wpdb->prefix . 'sv_enrollments';
		$progress = $wpdb->prefix . 'sv_progress';
		$out      = array( 'courses' => array(), 'dormant' => 0, 'trend' => array() );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names are internal.
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $enroll ) ) ) {
			$out['courses'] = (array) $wpdb->get_results(
				"SELECT e.course_id, COUNT(*) enrolled, SUM(e.status='completed' OR e.completed_at IS NOT NULL) completed, (SELECT COUNT(*) FROM {$progress} p WHERE p.course_id = e.course_id) lessons_done FROM {$enroll} e GROUP BY e.course_id ORDER BY enrolled DESC LIMIT 30",
				ARRAY_A
			);
			foreach ( $out['courses'] as &$r ) {
				$r['course_name'] = get_the_title( (int) $r['course_id'] ) ?: ( 'Course #' . $r['course_id'] );
				$r['rate']        = $r['enrolled'] > 0 ? round( $r['completed'] / $r['enrolled'] * 100, 1 ) : 0;
			}
			$cutoff         = gmdate( 'Y-m-d H:i:s', strtotime( '-30 days' ) );
			$out['dormant'] = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$enroll} e WHERE e.status = 'active' AND NOT EXISTS (SELECT 1 FROM {$progress} p WHERE p.user_id = e.user_id AND p.course_id = e.course_id AND p.completed_at >= %s)",
					$cutoff
				)
			);
		}
		$out['trend'] = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT date, lessons_completed FROM ' . Schema::daily_table() . ' WHERE date >= %s AND date < %s ORDER BY date ASC', substr( $start, 0, 10 ), substr( $end, 0, 10 ) ), ARRAY_A );
		// phpcs:enable
		return $out;
	}

	public static function click_alerts( string $start, string $end, string $type, int $limit = 20 ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is internal.
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT page_url, JSON_UNQUOTE(JSON_EXTRACT(props,'$.el')) el, JSON_UNQUOTE(JSON_EXTRACT(props,'$.text')) txt, COUNT(*) n FROM " . Schema::events_table() . " WHERE event_type = %s AND created_at >= %s AND created_at < %s GROUP BY page_url, el, txt ORDER BY n DESC LIMIT %d", $type, $start, $end, $limit ), ARRAY_A );
	}

	public static function top_clicked_elements( string $start, string $end, string $page_url = '', int $limit = 30 ): array {
		global $wpdb;
		$e = Schema::events_table();
		if ( '' !== $page_url ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is internal.
			return (array) $wpdb->get_results( $wpdb->prepare( "SELECT JSON_UNQUOTE(JSON_EXTRACT(props,'$.el')) el, JSON_UNQUOTE(JSON_EXTRACT(props,'$.text')) txt, JSON_UNQUOTE(JSON_EXTRACT(props,'$.href')) href, COUNT(*) clicks FROM {$e} WHERE event_type='element_click' AND page_url = %s AND created_at >= %s AND created_at < %s GROUP BY el, txt, href ORDER BY clicks DESC LIMIT %d", $page_url, $start, $end, $limit ), ARRAY_A );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is internal.
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT page_url, JSON_UNQUOTE(JSON_EXTRACT(props,'$.el')) el, JSON_UNQUOTE(JSON_EXTRACT(props,'$.text')) txt, COUNT(*) clicks FROM {$e} WHERE event_type='element_click' AND created_at >= %s AND created_at < %s GROUP BY page_url, el, txt ORDER BY clicks DESC LIMIT %d", $start, $end, $limit ), ARRAY_A );
	}

	/** Heatmap buckets for one page: 25 cols x 50 rows over normalized 0-1000 coords. */
	public static function heatmap( string $start, string $end, string $page_url ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is internal.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT FLOOR(CAST(JSON_UNQUOTE(JSON_EXTRACT(props,'$.x')) AS UNSIGNED)/40) cx, FLOOR(CAST(JSON_UNQUOTE(JSON_EXTRACT(props,'$.y')) AS UNSIGNED)/20) cy, COUNT(*) n FROM " . Schema::events_table() . " WHERE event_type IN ('element_click','rage_click','dead_click') AND page_url = %s AND created_at >= %s AND created_at < %s GROUP BY cx, cy", $page_url, $start, $end ), ARRAY_A );
		$grid = array();
		$max  = 0;
		foreach ( (array) $rows as $r ) {
			$grid[ (int) $r['cy'] ][ (int) $r['cx'] ] = (int) $r['n'];
			$max = max( $max, (int) $r['n'] );
		}
		return array( 'grid' => $grid, 'max' => $max );
	}

	public static function exit_pages( string $start, string $end, int $limit = 20 ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is internal.
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT exit_url, COUNT(*) exits FROM ' . Schema::sessions_table() . " WHERE last_seen >= %s AND last_seen < %s AND exit_url <> '' GROUP BY exit_url ORDER BY exits DESC LIMIT %d", $start, $end, $limit ), ARRAY_A );
	}

	/** Most common session page sequences (first 5 pages). */
	public static function click_paths( string $start, string $end, int $limit = 15 ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is internal.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT session_id, page_url FROM " . Schema::events_table() . " WHERE event_type='pageview' AND created_at >= %s AND created_at < %s ORDER BY session_id, id LIMIT 5000", $start, $end ), ARRAY_A );
		$paths = array();
		foreach ( (array) $rows as $r ) {
			$path = wp_parse_url( $r['page_url'], PHP_URL_PATH ) ?: '/';
			if ( ! isset( $paths[ $r['session_id'] ] ) ) {
				$paths[ $r['session_id'] ] = array();
			}
			if ( count( $paths[ $r['session_id'] ] ) < 5 ) {
				$paths[ $r['session_id'] ][] = $path;
			}
		}
		$counts = array();
		foreach ( $paths as $seq ) {
			$key = implode( ' → ', $seq );
			$counts[ $key ] = ( $counts[ $key ] ?? 0 ) + 1;
		}
		arsort( $counts );
		$out = array();
		foreach ( array_slice( $counts, 0, $limit, true ) as $key => $n ) {
			$out[] = array( 'path' => $key, 'sessions' => $n );
		}
		return $out;
	}

	/** Per-page performance: views, uniques, avg time, exit rate, conversion contribution. */
	public static function page_performance( string $start, string $end, int $limit = 30 ): array {
		global $wpdb;
		$e = Schema::events_table();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is internal.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT pv.page_url, pv.page_title, pv.views, pv.uniques, pv.sessions,
					COALESCE(t.avg_seconds,0) avg_seconds,
					COALESCE(x.exits,0) exits,
					COALESCE(c.conv_sessions,0) conv_sessions
				FROM (
					SELECT page_url, page_title, COUNT(*) views, COUNT(DISTINCT visitor_id) uniques, COUNT(DISTINCT session_id) sessions
					FROM {$e} WHERE event_type='pageview' AND created_at >= %s AND created_at < %s GROUP BY page_url, page_title
				) pv
				LEFT JOIN (
					SELECT page_url, AVG(TIMESTAMPDIFF(SECOND, created_at, next_at)) avg_seconds FROM (
						SELECT page_url, created_at, LEAD(created_at) OVER (PARTITION BY session_id ORDER BY id) next_at
						FROM {$e} WHERE session_id <> '' AND created_at >= %s AND created_at < %s
					) s WHERE next_at IS NOT NULL AND TIMESTAMPDIFF(SECOND, created_at, next_at) < 1800 GROUP BY page_url
				) t ON t.page_url = pv.page_url
				LEFT JOIN (
					SELECT exit_url, COUNT(*) exits FROM " . Schema::sessions_table() . " WHERE last_seen >= %s AND last_seen < %s GROUP BY exit_url
				) x ON x.exit_url = pv.page_url
				LEFT JOIN (
					SELECT p.page_url, COUNT(DISTINCT p.session_id) conv_sessions FROM {$e} p
					JOIN {$e} c2 ON c2.session_id = p.session_id AND c2.event_type='checkout_start'
					WHERE p.event_type='pageview' AND p.created_at >= %s AND p.created_at < %s GROUP BY p.page_url
				) c ON c.page_url = pv.page_url
				ORDER BY pv.views DESC LIMIT %d",
				$start, $end, $start, $end, $start, $end, $start, $end, $limit
			),
			ARRAY_A
		);
		// phpcs:enable
		$rows = (array) $rows;
		foreach ( $rows as &$r ) {
			$r['exit_rate'] = $r['sessions'] > 0 ? round( $r['exits'] / $r['sessions'] * 100, 1 ) : 0;
			$r['conv_rate'] = $r['sessions'] > 0 ? round( $r['conv_sessions'] / $r['sessions'] * 100, 1 ) : 0;
			$r['avg_seconds'] = round( (float) $r['avg_seconds'] );
		}
		unset( $r );
		return $rows;
	}

	public static function geo_breakdown( string $start, string $end ): array {
		global $wpdb;
		$s = Schema::sessions_table();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is internal.
		return array(
			'countries' => (array) $wpdb->get_results( $wpdb->prepare( "SELECT country, COUNT(*) sessions FROM {$s} WHERE first_seen >= %s AND first_seen < %s AND country <> '' GROUP BY country ORDER BY sessions DESC LIMIT 20", $start, $end ), ARRAY_A ),
			'regions'   => (array) $wpdb->get_results( $wpdb->prepare( "SELECT country, region, COUNT(*) sessions FROM {$s} WHERE first_seen >= %s AND first_seen < %s AND region <> '' GROUP BY country, region ORDER BY sessions DESC LIMIT 20", $start, $end ), ARRAY_A ),
			'cities'    => (array) $wpdb->get_results( $wpdb->prepare( "SELECT country, region, city, COUNT(*) sessions FROM {$s} WHERE first_seen >= %s AND first_seen < %s AND city <> '' GROUP BY country, region, city ORDER BY sessions DESC LIMIT 20", $start, $end ), ARRAY_A ),
		);
		// phpcs:enable
	}

	public static function tech_breakdown( string $start, string $end ): array {
		global $wpdb;
		$e = Schema::events_table();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is internal.
		return array(
			'devices'  => (array) $wpdb->get_results( $wpdb->prepare( "SELECT device, COUNT(DISTINCT session_id) sessions FROM {$e} WHERE event_type='pageview' AND created_at >= %s AND created_at < %s GROUP BY device ORDER BY sessions DESC", $start, $end ), ARRAY_A ),
			'browsers' => (array) $wpdb->get_results( $wpdb->prepare( "SELECT browser, COUNT(DISTINCT session_id) sessions FROM {$e} WHERE event_type='pageview' AND created_at >= %s AND created_at < %s GROUP BY browser ORDER BY sessions DESC", $start, $end ), ARRAY_A ),
			'os'       => (array) $wpdb->get_results( $wpdb->prepare( "SELECT os, COUNT(DISTINCT session_id) sessions FROM {$e} WHERE event_type='pageview' AND created_at >= %s AND created_at < %s GROUP BY os ORDER BY sessions DESC", $start, $end ), ARRAY_A ),
		);
		// phpcs:enable
	}

	/** Overview totals computed live for a segment (daily aggregates are unsegmented). */
	public static function segmented_totals( string $start, string $end, string $segment ): array {
		global $wpdb;
		$e = Schema::events_table();
		$s = Schema::sessions_table();
		$f = Segments::session_filter( $segment, $start, $end, 's' );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names are internal; filter SQL is built from allowlisted segments.
		$sess = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$s} s WHERE s.first_seen >= %s AND s.first_seen < %s" . $f['sql'], array_merge( array( $start, $end ), $f['args'] ) ) );
		$users = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT s.visitor_id) FROM {$s} s WHERE s.first_seen >= %s AND s.first_seen < %s AND s.visitor_id <> ''" . $f['sql'], array_merge( array( $start, $end ), $f['args'] ) ) );
		$pv = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$e} e JOIN {$s} s ON s.session_id = e.session_id WHERE e.event_type='pageview' AND e.created_at >= %s AND e.created_at < %s" . $f['sql'], array_merge( array( $start, $end ), $f['args'] ) ) );
		// phpcs:enable
		$base = self::totals( $start, $end );
		return array(
			'users'           => (float) $users,
			'new_users'       => 'new' === $segment ? (float) $users : 0.0,
			'sess'            => (float) $sess,
			'pv'              => (float) $pv,
			'purchases'       => $base['purchases'],
			'revenue'         => $base['revenue'],
			'enrollments'     => $base['enrollments'],
			'lessons'         => $base['lessons'],
			'certs'           => $base['certs'],
			'conversion_rate' => $sess > 0 ? round( $base['purchases'] / $sess * 100, 2 ) : 0.0,
		);
	}

	public static function realtime(): array {
		global $wpdb;
		$sessions = Schema::sessions_table();
		$events   = Schema::events_table();
		$cutoff   = gmdate( 'Y-m-d H:i:s', strtotime( '-5 minutes', current_time( 'timestamp' ) ) ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested -- site-local comparison.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names are internal.
		$active = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$sessions} WHERE last_seen >= %s", $cutoff ) );
		$feed   = (array) $wpdb->get_results( "SELECT event_type, page_url, page_title, device, country, created_at FROM {$events} ORDER BY id DESC LIMIT 30", ARRAY_A );
		$pages  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT page_url, COUNT(*) views FROM {$events} WHERE event_type='pageview' AND created_at >= %s GROUP BY page_url ORDER BY views DESC LIMIT 10", gmdate( 'Y-m-d H:i:s', strtotime( '-30 minutes', current_time( 'timestamp' ) ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested
		// phpcs:enable
		return array( 'active' => $active, 'feed' => $feed, 'pages' => $pages );
	}
}
