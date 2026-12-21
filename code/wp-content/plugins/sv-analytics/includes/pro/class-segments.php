<?php
/**
 * Analytics Pro behavioral segments.
 *
 * @package Skillzversity\Analytics
 */

namespace Skillzversity\Analytics\Pro;

defined( 'ABSPATH' ) || exit;

final class Segments {

	/** @return array<string,string> */
	public static function definitions(): array {
		return array(
			'all'       => __( 'All visitors', 'sv-analytics' ),
			'new'       => __( 'New visitors', 'sv-analytics' ),
			'returning' => __( 'Returning visitors', 'sv-analytics' ),
			'engaged'   => __( 'Engaged learners (3+ lessons / 7 days)', 'sv-analytics' ),
			'buyers'    => __( 'Buyers', 'sv-analytics' ),
			'dormant'   => __( 'At-risk / dormant students', 'sv-analytics' ),
			'completers'=> __( 'Completers (certificate earned)', 'sv-analytics' ),
		);
	}

	public static function current(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only report filter.
		$seg = isset( $_GET['segment'] ) ? sanitize_key( wp_unslash( $_GET['segment'] ) ) : 'all';
		return array_key_exists( $seg, self::definitions() ) ? $seg : 'all';
	}

	/** User IDs for user-based segments (empty array = not user-based). @return int[] */
	public static function user_ids( string $segment ): array {
		global $wpdb;
		$events   = Schema::events_table();
		$enroll   = $wpdb->prefix . 'sv_enrollments';
		$progress = $wpdb->prefix . 'sv_progress';
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names are internal.
		switch ( $segment ) {
			case 'engaged':
				$cutoff = gmdate( 'Y-m-d H:i:s', strtotime( '-7 days' ) );
				return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT user_id FROM {$events} WHERE event_type='lesson_completed' AND user_id IS NOT NULL AND created_at >= %s GROUP BY user_id HAVING COUNT(*) >= 3", $cutoff ) ) );
			case 'buyers':
				return array_map( 'intval', (array) $wpdb->get_col( "SELECT DISTINCT user_id FROM {$events} WHERE event_type='purchase' AND user_id IS NOT NULL" ) );
			case 'completers':
				return array_map( 'intval', (array) $wpdb->get_col( "SELECT DISTINCT user_id FROM {$events} WHERE event_type='certificate_issued' AND user_id IS NOT NULL" ) );
			case 'dormant':
				if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $enroll ) ) ) {
					return array();
				}
				$cutoff = gmdate( 'Y-m-d H:i:s', strtotime( '-30 days' ) );
				return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT e.user_id FROM {$enroll} e WHERE e.status='active' AND NOT EXISTS (SELECT 1 FROM {$progress} p WHERE p.user_id = e.user_id AND p.course_id = e.course_id AND p.completed_at >= %s)", $cutoff ) ) );
			default:
				return array();
		}
		// phpcs:enable
	}

	public static function is_user_based( string $segment ): bool {
		return in_array( $segment, array( 'engaged', 'buyers', 'dormant', 'completers' ), true );
	}

	/**
	 * SQL fragment + args restricting a sessions/events query to a segment.
	 * $alias is the table alias used for sessions (visitor columns) or events.
	 *
	 * @return array{sql:string,args:array}
	 */
	public static function session_filter( string $segment, string $start, string $end, string $alias = 's' ): array {
		if ( 'new' === $segment ) {
			return array(
				'sql'  => " AND {$alias}.visitor_id IN (SELECT visitor_id FROM " . Schema::sessions_table() . " GROUP BY visitor_id HAVING MIN(first_seen) >= %s AND MIN(first_seen) < %s)",
				'args' => array( $start, $end ),
			);
		}
		if ( 'returning' === $segment ) {
			return array(
				'sql'  => " AND {$alias}.visitor_id IN (SELECT visitor_id FROM " . Schema::sessions_table() . " GROUP BY visitor_id HAVING MIN(first_seen) < %s)",
				'args' => array( $start ),
			);
		}
		if ( self::is_user_based( $segment ) ) {
			$ids = self::user_ids( $segment );
			if ( ! $ids ) {
				return array( 'sql' => ' AND 1=0', 'args' => array() );
			}
			return array( 'sql' => " AND {$alias}.user_id IN (" . implode( ',', $ids ) . ')', 'args' => array() );
		}
		return array( 'sql' => '', 'args' => array() );
	}

	/** Segment sizes for the Audience view. @return array<string,int> */
	public static function sizes(): array {
		global $wpdb;
		$sessions = Schema::sessions_table();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names are internal.
		$visitors  = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT visitor_id) FROM {$sessions} WHERE visitor_id <> ''" );
		$returning = (int) $wpdb->get_var( "SELECT COUNT(*) FROM (SELECT visitor_id FROM {$sessions} WHERE visitor_id <> '' GROUP BY visitor_id HAVING COUNT(*) > 1) t" );
		// phpcs:enable
		return array(
			'visitors'   => $visitors,
			'new'        => max( 0, $visitors - $returning ),
			'returning'  => $returning,
			'engaged'    => count( self::user_ids( 'engaged' ) ),
			'buyers'     => count( self::user_ids( 'buyers' ) ),
			'dormant'    => count( self::user_ids( 'dormant' ) ),
			'completers' => count( self::user_ids( 'completers' ) ),
		);
	}
}
