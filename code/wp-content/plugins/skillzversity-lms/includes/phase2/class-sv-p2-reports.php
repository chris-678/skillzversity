<?php
/**
 * Phase 2 (Workstream C): Reports dashboard + Gradebook.
 *
 * All aggregates are transient-cached (10 min) with the date range and a
 * cache-version in the key; the version bumps on enrollment/completion/
 * order events so numbers stay fresh without hammering the database.
 * Charts are inline SVG (no chart libraries). CSV exports stream.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_P2_Reports {

	private static $registered = false;
	const CACHE_TTL = 600;
	const PER_PAGE  = 25;

	public static function register() {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;

		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 30 );
		add_action( 'admin_post_sv_p2_export_report', array( __CLASS__, 'handle_export_report' ) );
		add_action( 'admin_post_sv_p2_export_gradebook', array( __CLASS__, 'handle_export_gradebook' ) );
		add_action( 'sv_user_enrolled', array( __CLASS__, 'bump_cache' ) );
		add_action( 'sv_course_completed', array( __CLASS__, 'bump_cache' ) );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'bump_cache' ) );
		add_action( 'admin_menu', array( __CLASS__, 'maybe_remove_gradebook_menu' ), 99 );
		add_shortcode( 'sv_my_grades', array( __CLASS__, 'shortcode_my_grades' ) );
		add_filter( 'sv_dashboard_sections', array( __CLASS__, 'dashboard_sections' ) );
	}

	// ---------------------------------------------------------------------
	// Gradebook settings
	// ---------------------------------------------------------------------

	public static function gradebook_enabled() {
		return class_exists( 'SV_Settings' ) ? SV_Settings::bool( 'gradebook_enable', true ) : true;
	}

	public static function show_grades_to_students() {
		return self::gradebook_enabled() && ( class_exists( 'SV_Settings' ) ? SV_Settings::bool( 'gradebook_show_students', true ) : true );
	}

	public static function passing_percent() {
		if ( class_exists( 'SV_Settings' ) ) {
			return max( 1, min( 100, (float) SV_Settings::get( 'gradebook_passing_percent', 70 ) ) );
		}
		return 70.0;
	}

	public static function quiz_grade_mode() {
		$mode = class_exists( 'SV_Settings' ) ? (string) SV_Settings::get( 'quiz_final_grade', 'highest' ) : 'highest';
		return in_array( $mode, array( 'highest', 'average', 'first', 'last' ), true ) ? $mode : 'highest';
	}

	public static function assignment_grade_mode() {
		$mode = class_exists( 'SV_Settings' ) ? (string) SV_Settings::get( 'assignment_final_grade', 'highest' ) : 'highest';
		return in_array( $mode, array( 'highest', 'average', 'first', 'last' ), true ) ? $mode : 'highest';
	}

	public static function grade_mode_label( $mode ) {
		$labels = array(
			'highest' => __( 'highest grade', 'skillzversity-lms' ),
			'average' => __( 'average grade', 'skillzversity-lms' ),
			'first'   => __( 'first attempt', 'skillzversity-lms' ),
			'last'    => __( 'last attempt', 'skillzversity-lms' ),
		);
		return $labels[ $mode ] ?? $labels['highest'];
	}

	/**
	 * Final grade from chronological scores per the calculation mode.
	 *
	 * @param float[] $scores Chronological graded scores.
	 * @return float|null
	 */
	public static function final_grade( $scores, $mode ) {
		$scores = array_values( array_filter( (array) $scores, static function ( $v ) {
			return null !== $v && '' !== $v;
		} ) );
		if ( empty( $scores ) ) {
			return null;
		}
		$scores = array_map( 'floatval', $scores );
		switch ( $mode ) {
			case 'average':
				return round( array_sum( $scores ) / count( $scores ), 1 );
			case 'first':
				return round( $scores[0], 1 );
			case 'last':
				return round( $scores[ count( $scores ) - 1 ], 1 );
			case 'highest':
			default:
				return round( max( $scores ), 1 );
		}
	}

	public static function letter_grade( $percent ) {
		if ( null === $percent ) {
			return '';
		}
		return class_exists( 'SV_Settings' ) ? SV_Settings::letter_grade( (float) $percent ) : '';
	}

	/** Remove the Gradebook submenu when the gradebook is disabled. */
	public static function maybe_remove_gradebook_menu() {
		if ( ! self::gradebook_enabled() ) {
			remove_submenu_page( 'skillzversity-lms', 'sv-p2-gradebook' );
		}
	}

	public static function menu() {
		add_submenu_page( 'skillzversity-lms', __( 'Reports', 'skillzversity-lms' ), __( 'Reports', 'skillzversity-lms' ), 'sv_view_financial_reports', 'sv-p2-reports', array( __CLASS__, 'page_reports' ) );
		if ( self::gradebook_enabled() ) {
			add_submenu_page( 'skillzversity-lms', __( 'Gradebook', 'skillzversity-lms' ), __( 'Gradebook', 'skillzversity-lms' ), 'sv_view_learning_reports', 'sv-p2-gradebook', array( __CLASS__, 'page_gradebook' ) );
		}
	}

	public static function bump_cache() {
		update_option( 'sv_p2_report_cache_version', (int) get_option( 'sv_p2_report_cache_version', 1 ) + 1, false );
	}

	// ---------------------------------------------------------------------
	// Date range + caching
	// ---------------------------------------------------------------------

	/** Resolve the requested range. Returns array(from, to, preset, label). */
	public static function current_range() {
		$preset = isset( $_GET['sv_range'] ) ? sanitize_key( wp_unslash( $_GET['sv_range'] ) ) : '30'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$today  = current_time( 'Y-m-d' );
		if ( 'custom' === $preset ) {
			$from = isset( $_GET['sv_from'] ) ? sanitize_text_field( wp_unslash( $_GET['sv_from'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$to   = isset( $_GET['sv_to'] ) ? sanitize_text_field( wp_unslash( $_GET['sv_to'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$valid = static function ( $d ) {
				$dt = DateTime::createFromFormat( 'Y-m-d', (string) $d );
				return $dt && $dt->format( 'Y-m-d' ) === $d;
			};
			if ( $valid( $from ) && $valid( $to ) && $from <= $to ) {
				return array( 'from' => $from, 'to' => $to, 'preset' => 'custom', 'label' => $from . ' → ' . $to );
			}
			$preset = '30';
		}
		$days = in_array( $preset, array( '7', '30', '90' ), true ) ? (int) $preset : 30;
		$from = gmdate( 'Y-m-d', strtotime( $today . ' -' . ( $days - 1 ) . ' days' ) );
		return array(
			'from'   => $from,
			'to'     => $today,
			'preset' => (string) $days,
			'label'  => sprintf( __( 'Last %d days', 'skillzversity-lms' ), $days ),
		);
	}

	private static function cached( $name, $range, $producer ) {
		$version = (int) get_option( 'sv_p2_report_cache_version', 1 );
		$key     = 'sv_p2_rep_' . $version . '_' . $name . '_' . md5( $range['from'] . '|' . $range['to'] );
		$value   = get_transient( $key );
		if ( false === $value ) {
			$value = call_user_func( $producer, $range );
			set_transient( $key, $value, self::CACHE_TTL );
		}
		return $value;
	}

	// ---------------------------------------------------------------------
	// Data producers (indexed aggregates)
	// ---------------------------------------------------------------------

	public static function data_enrollments_series( $range ) {
		return self::cached( 'series', $range, static function ( $range ) {
			global $wpdb;
			$table = SV_DB::table( 'enrollments' );
			$rows  = $wpdb->get_results( $wpdb->prepare(
				"SELECT DATE(enrolled_at) AS day, COUNT(*) AS total FROM {$table} WHERE enrolled_at >= %s AND enrolled_at < %s GROUP BY DATE(enrolled_at) ORDER BY day ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$range['from'] . ' 00:00:00',
				gmdate( 'Y-m-d', strtotime( $range['to'] . ' +1 day' ) ) . ' 00:00:00'
			) );
			$by_day = array();
			foreach ( (array) $rows as $row ) {
				$by_day[ $row->day ] = (int) $row->total;
			}
			$series = array();
			$cursor = strtotime( $range['from'] );
			$end    = strtotime( $range['to'] );
			while ( $cursor <= $end ) {
				$day      = gmdate( 'Y-m-d', $cursor );
				$series[] = array( 'day' => $day, 'total' => $by_day[ $day ] ?? 0 );
				$cursor   = strtotime( '+1 day', $cursor );
			}
			return $series;
		} );
	}

	/**
	 * Revenue scan (A-6/A-7): live gateway revenue net of refunds,
	 * with migrated Tutor records totalled separately (not cash).
	 * Gross uses WooCommerce order totals on paid orders
	 * (completed/processing/refunded) so the headline reconciles
	 * to WooCommerce; per-course figures are line-item totals net
	 * of each course's refund share (allocated by item totals).
	 */
	private static function revenue_scan( $range ) {
		return self::cached( 'revenue_scan', $range, static function ( $range ) {
			$by_course = array();
			$summary   = array(
				'live_gross'       => 0.0,
				'refunds'          => 0.0,
				'live_net'         => 0.0,
				'legacy_gross'     => 0.0,
				'legacy_refunds'   => 0.0,
				'legacy_net'       => 0.0,
				'legacy_count'     => 0,
				'unmapped_gross'   => 0.0,
				'unmapped_refunds' => 0.0,
				'other_charges'    => 0.0,
				'mapped_gross'     => 0.0,
			);
			if ( ! function_exists( 'wc_get_orders' ) ) {
				return array( 'by_course' => array(), 'summary' => $summary );
			}
			$is_legacy = static function ( $order ) {
				return 'sv-tutor-import' === $order->get_created_via() || 'tutor-legacy' === $order->get_payment_method();
			};
			$course_of = static function ( $item ) {
				$cid = SV_Enrollment::course_for_product( $item->get_product_id() );
				if ( ! $cid && $item->get_variation_id() ) {
					$cid = SV_Enrollment::course_for_product( $item->get_variation_id() );
				}
				return (int) $cid;
			};
			$date_arg = $range['from'] . '...' . $range['to'];
			$orders   = wc_get_orders( array(
				'type'         => 'shop_order',
				'status'       => array( 'completed', 'processing', 'refunded' ),
				'date_created' => $date_arg,
				'limit'        => -1,
				'return'       => 'objects',
			) );
			foreach ( (array) $orders as $order ) {
				if ( $order instanceof WC_Order_Refund ) {
					continue;
				}
				if ( $is_legacy( $order ) ) {
					$summary['legacy_gross'] += (float) $order->get_total();
					if ( 'refunded' !== $order->get_status() ) {
						$summary['legacy_count']++;
					}
					continue;
				}
				$summary['live_gross'] += (float) $order->get_total();
				$item_sum = 0.0;
				foreach ( $order->get_items() as $item ) {
					$total     = (float) $item->get_total();
					$item_sum += $total;
					$course_id = $course_of( $item );
					if ( ! $course_id ) {
						$summary['unmapped_gross'] += $total;
						continue;
					}
					$summary['mapped_gross'] += $total;
					if ( ! isset( $by_course[ $course_id ] ) ) {
						$by_course[ $course_id ] = array( 'course_id' => $course_id, 'revenue' => 0.0, 'gross' => 0.0, 'refunds' => 0.0, 'orders' => 0, 'units' => 0 );
					}
					$by_course[ $course_id ]['gross']   += $total;
					$by_course[ $course_id ]['revenue'] += $total;
					$by_course[ $course_id ]['orders']++;
					$by_course[ $course_id ]['units'] += max( 1, (int) $item->get_quantity() );
				}
				$summary['other_charges'] += (float) $order->get_total() - $item_sum;
			}
			$refunds = wc_get_orders( array(
				'type'         => 'shop_order_refund',
				'date_created' => $date_arg,
				'limit'        => -1,
				'return'       => 'objects',
			) );
			foreach ( (array) $refunds as $refund ) {
				$parent = wc_get_order( (int) $refund->get_parent_id() );
				if ( ! $parent ) {
					continue;
				}
				$amount = abs( (float) $refund->get_total() );
				if ( $is_legacy( $parent ) ) {
					$summary['legacy_refunds'] += $amount;
					continue;
				}
				$summary['refunds'] += $amount;
				$item_sum      = 0.0;
				$course_totals = array();
				$unmapped_sum  = 0.0;
				foreach ( $parent->get_items() as $item ) {
					$total     = (float) $item->get_total();
					$item_sum += $total;
					$cid       = $course_of( $item );
					if ( $cid ) {
						$course_totals[ $cid ] = ( $course_totals[ $cid ] ?? 0 ) + $total;
					} else {
						$unmapped_sum += $total;
					}
				}
				foreach ( $course_totals as $cid => $total ) {
					$share = $item_sum > 0 ? $amount * ( $total / $item_sum ) : $amount / max( 1, count( $course_totals ) );
					if ( ! isset( $by_course[ $cid ] ) ) {
						$by_course[ $cid ] = array( 'course_id' => $cid, 'revenue' => 0.0, 'gross' => 0.0, 'refunds' => 0.0, 'orders' => 0, 'units' => 0 );
					}
					$by_course[ $cid ]['refunds'] += $share;
					$by_course[ $cid ]['revenue'] -= $share;
				}
				$summary['unmapped_refunds'] += $item_sum > 0 ? $amount * ( $unmapped_sum / $item_sum ) : ( $course_totals ? 0.0 : $amount );
			}
			$summary['live_net']   = $summary['live_gross'] - $summary['refunds'];
			$summary['legacy_net'] = $summary['legacy_gross'] - $summary['legacy_refunds'];
			$rows = array_values( $by_course );
			usort( $rows, static function ( $a, $b ) {
				return $b['revenue'] <=> $a['revenue'];
			} );
			return array( 'by_course' => $rows, 'summary' => $summary );
		} );
	}

	public static function data_revenue_by_course( $range ) {
		$scan = self::revenue_scan( $range );
		return $scan['by_course'];
	}

	public static function data_revenue_summary( $range ) {
		$scan = self::revenue_scan( $range );
		return $scan['summary'];
	}

	public static function data_completion_rates( $range ) {
		return self::cached( 'completion', $range, static function ( $range ) {
			global $wpdb;
			$table = SV_DB::table( 'enrollments' );
			$rows  = $wpdb->get_results( $wpdb->prepare(
				"SELECT course_id, COUNT(*) AS enrolled, SUM(status = 'completed') AS completed FROM {$table} WHERE enrolled_at >= %s AND enrolled_at < %s GROUP BY course_id ORDER BY enrolled DESC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$range['from'] . ' 00:00:00',
				gmdate( 'Y-m-d', strtotime( $range['to'] . ' +1 day' ) ) . ' 00:00:00'
			) );
			$out = array();
			foreach ( (array) $rows as $row ) {
				$enrolled  = (int) $row->enrolled;
				$completed = (int) $row->completed;
				$out[]     = array(
					'course_id' => (int) $row->course_id,
					'enrolled'  => $enrolled,
					'completed' => $completed,
					'rate'      => $enrolled > 0 ? round( $completed * 100 / $enrolled, 1 ) : 0,
				);
			}
			return $out;
		} );
	}

	public static function data_top_courses( $range, $limit = 10 ) {
		$rates = self::data_completion_rates( $range );
		return array_slice( $rates, 0, $limit );
	}

	public static function data_active_students() {
		$version = (int) get_option( 'sv_p2_report_cache_version', 1 );
		$key     = 'sv_p2_rep_' . $version . '_active_' . current_time( 'Y-m-d' );
		$value   = get_transient( $key );
		if ( false !== $value ) {
			return $value;
		}
		global $wpdb;
		$progress = SV_DB::table( 'progress' );
		$attempts = SV_DB::table( 'quiz_attempts' );
		$count    = static function ( $days ) use ( $wpdb, $progress, $attempts ) {
			$since = gmdate( 'Y-m-d H:i:s', strtotime( current_time( 'mysql' ) . ' -' . $days . ' days' ) );
			return (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(DISTINCT user_id) FROM (SELECT user_id FROM {$progress} WHERE completed_at >= %s UNION SELECT user_id FROM {$attempts} WHERE created_at >= %s) AS active_users", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$since,
				$since
			) );
		};
		$value = array( 'd7' => $count( 7 ), 'd30' => $count( 30 ) );
		set_transient( $key, $value, self::CACHE_TTL );
		return $value;
	}

	public static function data_kpis( $range ) {
		return self::cached( 'kpis', $range, static function ( $range ) {
			global $wpdb;
			$table   = SV_DB::table( 'enrollments' );
			$from    = $range['from'] . ' 00:00:00';
			$to      = gmdate( 'Y-m-d', strtotime( $range['to'] . ' +1 day' ) ) . ' 00:00:00';
			$enrolled = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE enrolled_at >= %s AND enrolled_at < %s", $from, $to ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$completed = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status = 'completed' AND completed_at >= %s AND completed_at < %s", $from, $to ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$students  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT user_id) FROM {$table} WHERE enrolled_at >= %s AND enrolled_at < %s", $from, $to ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			return array( 'enrolled' => $enrolled, 'completed' => $completed, 'students' => $students );
		} );
	}

	// ---------------------------------------------------------------------
	// SVG chart helpers (no libraries)
	// ---------------------------------------------------------------------

	private static function svg_series_chart( $series ) {
		$width  = 760;
		$height = 250;
		$pad_l  = 44;
		$pad_r  = 12;
		$pad_t  = 16;
		$pad_b  = 30;
		$plot_w = $width - $pad_l - $pad_r;
		$plot_h = $height - $pad_t - $pad_b;
		$max    = 1;
		foreach ( $series as $point ) {
			$max = max( $max, (int) $point['total'] );
		}
		$count  = max( 1, count( $series ) );
		$step   = $plot_w / $count;
		$bar_w  = max( 2, min( 26, $step * 0.62 ) );
		$points = array();
		$bars   = '';
		foreach ( $series as $i => $point ) {
			$x       = $pad_l + $i * $step + ( $step - $bar_w ) / 2;
			$h       = $plot_h * ( (int) $point['total'] / $max );
			$y       = $pad_t + $plot_h - $h;
			$bars   .= sprintf( '<rect x="%.1f" y="%.1f" width="%.1f" height="%.1f" rx="2" fill="#2563eb" opacity="0.75"><title>%s: %d</title></rect>', $x, $y, $bar_w, max( 0, $h ), esc_attr( $point['day'] ), (int) $point['total'] );
			$points[] = sprintf( '%.1f,%.1f', $pad_l + $i * $step + $step / 2, $y );
		}
		$line = count( $points ) > 1 ? '<polyline fill="none" stroke="#f59e0b" stroke-width="2.5" points="' . esc_attr( implode( ' ', $points ) ) . '"/>' : '';
		$axis_y = $pad_t + $plot_h;
		$first  = $series[0]['day'] ?? '';
		$last   = $series[ $count - 1 ]['day'] ?? '';
		$mid    = $series[ (int) floor( $count / 2 ) ]['day'] ?? '';
		return '<svg class="sv-p2-chart" viewBox="0 0 ' . $width . ' ' . $height . '" width="100%" role="img" aria-label="' . esc_attr__( 'Enrollments over time chart', 'skillzversity-lms' ) . '">'
			. '<line x1="' . $pad_l . '" y1="' . $axis_y . '" x2="' . ( $width - $pad_r ) . '" y2="' . $axis_y . '" stroke="#cbd5e1" stroke-width="1"/>'
			. '<text x="' . ( $pad_l - 6 ) . '" y="' . ( $pad_t + 4 ) . '" text-anchor="end" font-size="11" fill="#64748b">' . esc_html( $max ) . '</text>'
			. '<text x="' . ( $pad_l - 6 ) . '" y="' . $axis_y . '" text-anchor="end" font-size="11" fill="#64748b">0</text>'
			. $bars . $line
			. '<text x="' . $pad_l . '" y="' . ( $height - 8 ) . '" font-size="11" fill="#64748b">' . esc_html( $first ) . '</text>'
			. '<text x="' . ( $width / 2 ) . '" y="' . ( $height - 8 ) . '" text-anchor="middle" font-size="11" fill="#64748b">' . esc_html( $mid ) . '</text>'
			. '<text x="' . ( $width - $pad_r ) . '" y="' . ( $height - 8 ) . '" text-anchor="end" font-size="11" fill="#64748b">' . esc_html( $last ) . '</text>'
			. '</svg>';
	}

	private static function svg_hbar_chart( $rows, $value_key, $format ) {
		if ( empty( $rows ) ) {
			return '';
		}
		$max = 0.0;
		foreach ( $rows as $row ) {
			$max = max( $max, (float) $row[ $value_key ] );
		}
		$max     = max( $max, 0.01 );
		$bar_h   = 20;
		$gap     = 8;
		$label_w = 220;
		$width   = 760;
		$height  = count( $rows ) * ( $bar_h + $gap ) + 8;
		$out     = '<svg class="sv-p2-chart" viewBox="0 0 ' . $width . ' ' . $height . '" width="100%" role="img">';
		foreach ( $rows as $i => $row ) {
			$y     = 4 + $i * ( $bar_h + $gap );
			$w     = ( $width - $label_w - 110 ) * ( (float) $row[ $value_key ] / $max );
			$title = get_the_title( $row['course_id'] ) ?: ( '#' . $row['course_id'] );
			$out  .= '<text x="' . ( $label_w - 8 ) . '" y="' . ( $y + 14 ) . '" text-anchor="end" font-size="11" fill="#334155">' . esc_html( mb_strimwidth( $title, 0, 34, '…' ) ) . '</text>';
			$out  .= sprintf( '<rect x="%d" y="%d" width="%.1f" height="%d" rx="3" fill="#0e7c66"><title>%s</title></rect>', $label_w, $y, max( 2, $w ), $bar_h, esc_attr( $title ) );
			$out  .= '<text x="' . ( $label_w + $w + 8 ) . '" y="' . ( $y + 14 ) . '" font-size="11" fill="#334155">' . esc_html( call_user_func( $format, $row ) ) . '</text>';
		}
		$out .= '</svg>';
		return $out;
	}

	// ---------------------------------------------------------------------
	// Reports page
	// ---------------------------------------------------------------------

	private static function export_url( $type, $range, $extra = array() ) {
		$args = array_merge( array(
			'action'   => 'sv_p2_export_report',
			'type'     => $type,
			'sv_range' => $range['preset'],
			'sv_from'  => $range['from'],
			'sv_to'    => $range['to'],
		), $extra );
		return wp_nonce_url( add_query_arg( $args, admin_url( 'admin-post.php' ) ), 'sv_p2_export_report' );
	}

	public static function page_reports() {
		if ( ! current_user_can( 'sv_view_financial_reports' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		$range     = self::current_range();
		$kpis      = self::data_kpis( $range );
		$series    = self::data_enrollments_series( $range );
		$revenue   = self::data_revenue_by_course( $range );
		$rates     = self::data_completion_rates( $range );
		$top       = array_slice( $rates, 0, 10 );
		$active    = self::data_active_students();
		$total_rev = 0.0;
		foreach ( $revenue as $row ) {
			$total_rev += (float) $row['revenue'];
		}
		$rev_summary = self::data_revenue_summary( $range );
		$money = static function ( $amount ) {
			return class_exists( 'SV_P2_Tools' ) ? SV_P2_Tools::format_money( $amount ) : number_format_i18n( (float) $amount, 2 );
		};
		?>
		<div class="wrap sv-p2">
			<h1><?php esc_html_e( 'Reports', 'skillzversity-lms' ); ?></h1>
			<style>.sv-p2-cards{display:flex;gap:12px;flex-wrap:wrap;margin:14px 0}.sv-p2-card{background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:14px 18px;min-width:160px}.sv-p2-card b{display:block;font-size:24px;line-height:1.2}.sv-p2-card span{color:#646970}.sv-p2-chart{background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:8px;max-width:820px}</style>

			<form method="get" action="">
				<input type="hidden" name="page" value="sv-p2-reports">
				<label><?php esc_html_e( 'Range', 'skillzversity-lms' ); ?>
					<select name="sv_range" id="sv-p2-range">
						<option value="7" <?php selected( $range['preset'], '7' ); ?>><?php esc_html_e( 'Last 7 days', 'skillzversity-lms' ); ?></option>
						<option value="30" <?php selected( $range['preset'], '30' ); ?>><?php esc_html_e( 'Last 30 days', 'skillzversity-lms' ); ?></option>
						<option value="90" <?php selected( $range['preset'], '90' ); ?>><?php esc_html_e( 'Last 90 days', 'skillzversity-lms' ); ?></option>
						<option value="custom" <?php selected( $range['preset'], 'custom' ); ?>><?php esc_html_e( 'Custom…', 'skillzversity-lms' ); ?></option>
					</select>
				</label>
				<span id="sv-p2-custom" style="<?php echo 'custom' === $range['preset'] ? '' : 'display:none'; ?>">
					<label><?php esc_html_e( 'From', 'skillzversity-lms' ); ?> <input type="date" name="sv_from" value="<?php echo esc_attr( $range['from'] ); ?>"></label>
					<label><?php esc_html_e( 'To', 'skillzversity-lms' ); ?> <input type="date" name="sv_to" value="<?php echo esc_attr( $range['to'] ); ?>"></label>
				</span>
				<?php submit_button( __( 'Apply', 'skillzversity-lms' ), 'secondary', 'submit', false ); ?>
				<span class="description"><?php echo esc_html( $range['label'] ); ?> · <?php esc_html_e( 'Aggregates are cached for 10 minutes and refresh on new enrollments/orders.', 'skillzversity-lms' ); ?></span>
			</form>
			<script>document.getElementById('sv-p2-range').addEventListener('change',function(){document.getElementById('sv-p2-custom').style.display=this.value==='custom'?'':'none';});</script>

			<div class="sv-p2-cards">
				<div class="sv-p2-card"><b><?php echo esc_html( number_format_i18n( $kpis['enrolled'] ) ); ?></b><span><?php esc_html_e( 'Enrollments in range', 'skillzversity-lms' ); ?></span></div>
				<div class="sv-p2-card"><b><?php echo esc_html( number_format_i18n( $kpis['students'] ) ); ?></b><span><?php esc_html_e( 'Students enrolled', 'skillzversity-lms' ); ?></span></div>
				<div class="sv-p2-card"><b><?php echo esc_html( number_format_i18n( $kpis['completed'] ) ); ?></b><span><?php esc_html_e( 'Completions in range', 'skillzversity-lms' ); ?></span></div>
				<div class="sv-p2-card"><b><?php echo esc_html( $money( $rev_summary['live_net'] ) ); ?></b><span><?php esc_html_e( 'Live revenue in range (net of refunds)', 'skillzversity-lms' ); ?></span></div>
				<div class="sv-p2-card"><b><?php echo esc_html( number_format_i18n( $active['d7'] ) ); ?></b><span><?php esc_html_e( 'Active students (7 days)', 'skillzversity-lms' ); ?></span></div>
				<div class="sv-p2-card"><b><?php echo esc_html( number_format_i18n( $active['d30'] ) ); ?></b><span><?php esc_html_e( 'Active students (30 days)', 'skillzversity-lms' ); ?></span></div>
			</div>

			<h2><?php esc_html_e( 'Enrollments over time', 'skillzversity-lms' ); ?> <a class="button button-small" href="<?php echo esc_url( self::export_url( 'enrollments', $range ) ); ?>"><?php esc_html_e( 'CSV', 'skillzversity-lms' ); ?></a></h2>
			<?php echo self::svg_series_chart( $series ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SVG built with escaped values. ?>

			<h2><?php esc_html_e( 'Revenue by course', 'skillzversity-lms' ); ?> <a class="button button-small" href="<?php echo esc_url( self::export_url( 'revenue', $range ) ); ?>"><?php esc_html_e( 'CSV', 'skillzversity-lms' ); ?></a></h2>
			<p class="description"><?php echo esc_html( sprintf(
				/* translators: 1: gross live revenue, 2: refunds, 3: net live revenue, 4: migrated records amount, 5: migrated order count */
				__( 'Live revenue: %1$s gross − %2$s refunds = %3$s net. Migrated Tutor records (not cash): %4$s across %5$s orders, excluded from revenue. Course figures below are net of each course refund share.', 'skillzversity-lms' ),
				$money( $rev_summary['live_gross'] ),
				$money( $rev_summary['refunds'] ),
				$money( $rev_summary['live_net'] ),
				$money( $rev_summary['legacy_net'] ),
				number_format_i18n( $rev_summary['legacy_count'] )
			) ); ?></p>
			<?php if ( empty( $revenue ) ) : ?>
				<p><?php esc_html_e( 'No paid course orders in this range.', 'skillzversity-lms' ); ?></p>
			<?php else : ?>
				<?php echo self::svg_hbar_chart( array_slice( $revenue, 0, 10 ), 'revenue', static function ( $row ) use ( $money ) { return $money( $row['revenue'] ); } ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<table class="widefat striped" style="max-width:820px;margin-top:10px">
					<thead><tr><th><?php esc_html_e( 'Course', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Revenue (net)', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Gross', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Refunds', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Orders', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Units', 'skillzversity-lms' ); ?></th></tr></thead>
					<tbody>
					<?php foreach ( $revenue as $row ) : ?>
						<tr><td><?php echo esc_html( get_the_title( $row['course_id'] ) ); ?></td><td><?php echo esc_html( $money( $row['revenue'] ) ); ?></td><td><?php echo esc_html( $money( $row['gross'] ?? $row['revenue'] ) ); ?></td><td><?php echo esc_html( $money( $row['refunds'] ?? 0 ) ); ?></td><td><?php echo esc_html( $row['orders'] ); ?></td><td><?php echo esc_html( $row['units'] ); ?></td></tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Top courses by enrollments', 'skillzversity-lms' ); ?> <a class="button button-small" href="<?php echo esc_url( self::export_url( 'top_courses', $range ) ); ?>"><?php esc_html_e( 'CSV', 'skillzversity-lms' ); ?></a></h2>
			<?php echo self::svg_hbar_chart( $top, 'enrolled', static function ( $row ) { return number_format_i18n( $row['enrolled'] ); } ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>

			<h2><?php esc_html_e( 'Completion rate per course', 'skillzversity-lms' ); ?> <a class="button button-small" href="<?php echo esc_url( self::export_url( 'completion', $range ) ); ?>"><?php esc_html_e( 'CSV', 'skillzversity-lms' ); ?></a></h2>
			<?php if ( empty( $rates ) ) : ?>
				<p><?php esc_html_e( 'No enrollments in this range.', 'skillzversity-lms' ); ?></p>
			<?php else : ?>
				<table class="widefat striped" style="max-width:820px">
					<thead><tr><th><?php esc_html_e( 'Course', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Enrolled', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Completed', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Completion rate', 'skillzversity-lms' ); ?></th></tr></thead>
					<tbody>
					<?php foreach ( $rates as $row ) : ?>
						<tr>
							<td><?php echo esc_html( get_the_title( $row['course_id'] ) ); ?></td>
							<td><?php echo esc_html( number_format_i18n( $row['enrolled'] ) ); ?></td>
							<td><?php echo esc_html( number_format_i18n( $row['completed'] ) ); ?></td>
							<td><span style="display:inline-block;width:120px;height:10px;background:#e2e8f0;border-radius:5px;vertical-align:middle"><span style="display:block;height:10px;border-radius:5px;background:#0e7c66;width:<?php echo esc_attr( min( 100, (float) $row['rate'] ) ); ?>%"></span></span> <?php echo esc_html( $row['rate'] ); ?>%</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}

	// ---------------------------------------------------------------------
	// CSV exports (streamed)
	// ---------------------------------------------------------------------

	/** Write a report CSV to a stream (php://output in the handler). */
	public static function stream_report_csv( $type, $range, $stream ) {
		switch ( $type ) {
			case 'enrollments':
				fputcsv( $stream, array( 'date', 'enrollments' ) );
				foreach ( self::data_enrollments_series( $range ) as $point ) {
					fputcsv( $stream, array( $point['day'], $point['total'] ) );
				}
				break;
			case 'revenue':
				fputcsv( $stream, array( 'course_id', 'course', 'revenue_net', 'gross', 'refunds', 'orders', 'units' ) );
				foreach ( self::data_revenue_by_course( $range ) as $row ) {
					fputcsv( $stream, array( $row['course_id'], html_entity_decode( get_the_title( $row['course_id'] ), ENT_QUOTES, 'UTF-8' ), number_format( (float) $row['revenue'], 2, '.', '' ), number_format( (float) ( $row['gross'] ?? $row['revenue'] ), 2, '.', '' ), number_format( (float) ( $row['refunds'] ?? 0 ), 2, '.', '' ), $row['orders'], $row['units'] ) );
				}
				break;
			case 'completion':
			case 'top_courses':
				fputcsv( $stream, array( 'course_id', 'course', 'enrolled', 'completed', 'completion_rate_percent' ) );
				$rows = 'top_courses' === $type ? self::data_top_courses( $range ) : self::data_completion_rates( $range );
				foreach ( $rows as $row ) {
					fputcsv( $stream, array( $row['course_id'], html_entity_decode( get_the_title( $row['course_id'] ), ENT_QUOTES, 'UTF-8' ), $row['enrolled'], $row['completed'], $row['rate'] ) );
				}
				break;
			default:
				fputcsv( $stream, array( 'error', 'unknown report type' ) );
		}
	}

	public static function handle_export_report() {
		if ( ! current_user_can( 'sv_view_financial_reports' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		if ( ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'sv_p2_export_report' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			wp_die( esc_html__( 'Security check failed.', 'skillzversity-lms' ) );
		}
		$type  = isset( $_GET['type'] ) ? sanitize_key( wp_unslash( $_GET['type'] ) ) : 'enrollments'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$range = self::current_range();
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="sv-report-' . $type . '-' . $range['from'] . '-to-' . $range['to'] . '.csv"' );
		$stream = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		self::stream_report_csv( $type, $range, $stream );
		fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}

	// ---------------------------------------------------------------------
	// Gradebook
	// ---------------------------------------------------------------------

	/** Courses the current user may grade: admins all, instructors their own. */
	public static function gradebook_courses() {
		$courses = get_posts( array(
			'post_type'      => 'sv_course',
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'orderby'        => 'title',
			'order'          => 'ASC',
		) );
		if ( current_user_can( 'manage_options' ) ) {
			return $courses;
		}
		$user_id = get_current_user_id();
		return array_values( array_filter( $courses, static function ( $course ) use ( $user_id ) {
			return SV_CPT::is_course_instructor( $user_id, $course->ID );
		} ) );
	}

	public static function can_grade_course( $course_id ) {
		return current_user_can( 'manage_options' ) || SV_CPT::is_course_instructor( get_current_user_id(), $course_id );
	}

	/** Quiz columns for a course (from its curriculum). */
	public static function gradebook_quizzes( $course_id ) {
		$quizzes = array();
		foreach ( SV_CPT::get_curriculum( $course_id ) as $topic ) {
			foreach ( $topic['items'] as $item ) {
				if ( 'quiz' === $item['type'] ) {
					$post = get_post( $item['id'] );
					if ( $post ) {
						$quizzes[] = array(
							'id'           => $post->ID,
							'title'        => $post->post_title,
							'pass_percent' => (int) get_post_meta( $post->ID, '_sv_pass_percent', true ) ?: 70,
						);
					}
				}
			}
		}
		return $quizzes;
	}

	/**
	 * Assignment columns + scores. Workstream B models assignments as
	 * lessons (_sv_lesson_type = 'assignment') with grades in
	 * sv_assignment_submissions; that is the primary path. A generic
	 * table-driven fallback covers other shapes. Guarded throughout on
	 * the tables existing.
	 *
	 * Scores shape: scores[user_id][column_id] = array(score, passed, status)
	 * with score null while a submission awaits grading.
	 */
	public static function gradebook_assignments( $course_id ) {
		global $wpdb;
		$empty = array( 'columns' => array(), 'scores' => array() );
		if ( class_exists( 'SV_P2_Tools' ) && ! SV_P2_Tools::addon_enabled( 'assignments' ) ) {
			return $empty;
		}
		$submissions_table = SV_DB::table( 'assignment_submissions' );
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $submissions_table ) ) !== $submissions_table ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			return $empty;
		}

		// Primary: assignment lessons in this course's curriculum.
		$columns = array();
		foreach ( SV_CPT::get_curriculum( $course_id ) as $topic ) {
			foreach ( $topic['items'] as $item ) {
				if ( 'lesson' !== $item['type'] ) {
					continue;
				}
				$is_assignment = class_exists( 'SV_P2_Assignments' )
					? SV_P2_Assignments::is_assignment( $item['id'] )
					: get_post_meta( $item['id'], '_sv_lesson_type', true ) === 'assignment';
				if ( $is_assignment ) {
					$columns[] = array(
						'id'         => (int) $item['id'],
						'title'      => get_the_title( $item['id'] ),
						'max_points' => 100,
						'lesson'     => true,
					);
				}
			}
		}
		$scores = array();
		if ( $columns ) {
			$ids  = implode( ',', array_map( 'intval', array_column( $columns, 'id' ) ) );
			// All submission rows in chronological order; the final
			// grade per student+assignment follows the Assignment
			// Final Grade Calculation setting (the current schema
			// keeps one row per student+lesson, so this reduces to
			// that grade, but multiple rows are handled generically).
			$rows = $wpdb->get_results( "SELECT user_id, lesson_id, score, passed, status FROM {$submissions_table} WHERE lesson_id IN ({$ids}) ORDER BY submitted_at ASC, id ASC" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$grouped = array();
			foreach ( (array) $rows as $row ) {
				$grouped[ (int) $row->user_id ][ (int) $row->lesson_id ][] = $row;
			}
			$mode = self::assignment_grade_mode();
			foreach ( $grouped as $uid => $by_lesson ) {
				foreach ( $by_lesson as $lesson_id => $subs ) {
					$graded_scores = array();
					$last_status   = 'submitted';
					foreach ( $subs as $sub ) {
						$last_status = (string) $sub->status;
						if ( null !== $sub->score ) {
							$graded_scores[] = (float) $sub->score;
						}
					}
					$final = self::final_grade( $graded_scores, $mode );
					$pass_mark = 50;
					if ( class_exists( 'SV_P2_Assignments' ) ) {
						$config    = SV_P2_Assignments::config( $lesson_id );
						$pass_mark = (float) ( $config['pass_mark'] ?? 50 );
					}
					$scores[ $uid ][ $lesson_id ] = array(
						'score'  => $final,
						'passed' => null === $final ? null : $final >= $pass_mark,
						'status' => null === $final ? $last_status : 'graded',
					);
				}
			}
			return array( 'columns' => $columns, 'scores' => $scores );
		}

		// Fallback: standalone assignments table keyed by course_id.
		foreach ( array( 'p2_assignments', 'assignments' ) as $short ) {
			$table = SV_DB::table( $short );
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				continue;
			}
			$cols = array();
			foreach ( (array) $wpdb->get_results( "SHOW COLUMNS FROM {$table}" ) as $col ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$cols[] = $col->Field;
			}
			if ( ! in_array( 'course_id', $cols, true ) ) {
				continue;
			}
			$title_col = in_array( 'title', $cols, true ) ? 'title' : 'id';
			$rows      = $wpdb->get_results( $wpdb->prepare( "SELECT id, {$title_col} AS title FROM {$table} WHERE course_id = %d ORDER BY id ASC", (int) $course_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			foreach ( (array) $rows as $row ) {
				$columns[] = array( 'id' => (int) $row->id, 'title' => (string) $row->title, 'max_points' => null, 'lesson' => false );
			}
			if ( $columns ) {
				$ids  = implode( ',', array_map( 'intval', array_column( $columns, 'id' ) ) );
				$subs = $wpdb->get_results( "SELECT user_id, assignment_id, score FROM {$submissions_table} WHERE assignment_id IN ({$ids}) AND score IS NOT NULL ORDER BY submitted_at ASC, id ASC" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$grouped = array();
				foreach ( (array) $subs as $row ) {
					$grouped[ (int) $row->user_id ][ (int) $row->assignment_id ][] = (float) $row->score;
				}
				foreach ( $grouped as $uid => $by_assignment ) {
					foreach ( $by_assignment as $assignment_id => $list ) {
						$scores[ $uid ][ $assignment_id ] = array( 'score' => self::final_grade( $list, self::assignment_grade_mode() ), 'passed' => null, 'status' => 'graded' );
					}
				}
			}
			break;
		}
		return array( 'columns' => $columns, 'scores' => $scores );
	}

	/** One page of gradebook rows for a course. */
	public static function gradebook_rows( $course_id, $page = 1, $per_page = self::PER_PAGE ) {
		global $wpdb;
		$table   = SV_DB::table( 'enrollments' );
		$attempts_table = SV_DB::table( 'quiz_attempts' );
		$total   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE course_id = %d", (int) $course_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$offset  = max( 0, ( $page - 1 ) * $per_page );
		$students = $wpdb->get_results( $wpdb->prepare(
			"SELECT e.user_id, e.status, u.display_name, u.user_email FROM {$table} e JOIN {$wpdb->users} u ON u.ID = e.user_id WHERE e.course_id = %d ORDER BY u.display_name ASC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			(int) $course_id,
			(int) $per_page,
			(int) $offset
		) );
		$quizzes = self::gradebook_quizzes( $course_id );
		$assign  = self::gradebook_assignments( $course_id );

		// Final quiz grades per student/quiz (Quiz Final Grade
		// Calculation setting over graded attempts).
		$student_ids = array_map( static function ( $s ) { return (int) $s->user_id; }, (array) $students );
		$quiz_data   = self::quiz_finals( $student_ids, $quizzes );
		$finals      = $quiz_data['finals'];
		$attempted_any = $quiz_data['attempted'];
		$passing     = self::passing_percent();

		$out = array();
		foreach ( (array) $students as $student ) {
			$user_id = (int) $student->user_id;
			$quiz_scores = array();
			$graded      = array();
			foreach ( $quizzes as $quiz ) {
				$key = $user_id . ':' . $quiz['id'];
				if ( isset( $finals[ $key ] ) ) {
					$quiz_scores[ $quiz['id'] ] = $finals[ $key ];
					$graded[] = $finals[ $key ]['score'];
				} else {
					$quiz_scores[ $quiz['id'] ] = null;
				}
			}
			$assign_scores = $assign['scores'][ $user_id ] ?? array();
			foreach ( $assign_scores as $entry ) {
				if ( null !== $entry['score'] ) {
					$graded[] = (float) $entry['score'];
				}
			}
			$overall = $graded ? round( array_sum( $graded ) / count( $graded ), 1 ) : null;
			$passed  = null === $overall ? null : $overall >= $passing;
			$has_items = ! empty( $quizzes ) || ! empty( $assign['columns'] );
			$touched   = ! empty( $attempted_any[ $user_id ] ) || ! empty( $assign_scores );
			if ( null !== $overall ) {
				$status = $passed ? __( 'Passed', 'skillzversity-lms' ) : __( 'Failed', 'skillzversity-lms' );
			} elseif ( ! $has_items ) {
				$status = 'completed' === $student->status ? __( 'Completed', 'skillzversity-lms' ) : __( 'In progress', 'skillzversity-lms' );
			} elseif ( $touched ) {
				$status = __( 'In progress', 'skillzversity-lms' );
			} else {
				$status = __( 'Not attempted', 'skillzversity-lms' );
			}
			$out[] = array(
				'user_id'     => $user_id,
				'name'        => $student->display_name,
				'email'       => $student->user_email,
				'enroll_status' => $student->status,
				'progress'    => SV_Progress::course_percent( $user_id, $course_id ),
				'quiz_scores' => $quiz_scores,
				'assign_scores' => $assign_scores,
				'average'     => $overall,
				'overall'     => $overall,
				'letter'      => self::letter_grade( $overall ),
				'passed'      => $passed,
				'status'      => $status,
			);
		}
		return array(
			'rows'       => $out,
			'total'      => $total,
			'quizzes'    => $quizzes,
			'assignments' => $assign['columns'],
		);
	}

	/**
	 * Final quiz grades for a set of students.
	 *
	 * @param int[] $user_ids Students.
	 * @param array $quizzes  gradebook_quizzes() rows (id, pass_percent).
	 * @return array{finals:array,attempted:array} finals keyed "user:quiz"
	 *               => array(score, passed, attempts); attempted[user] bool
	 *               (any attempt row, including pending review).
	 */
	public static function quiz_finals( $user_ids, $quizzes ) {
		global $wpdb;
		$finals    = array();
		$attempted = array();
		$user_ids  = array_values( array_filter( array_map( 'intval', (array) $user_ids ) ) );
		if ( empty( $user_ids ) || empty( $quizzes ) ) {
			return array( 'finals' => $finals, 'attempted' => $attempted );
		}
		$attempts_table = SV_DB::table( 'quiz_attempts' );
		$user_list = implode( ',', $user_ids );
		$quiz_list = implode( ',', array_map( static function ( $q ) { return (int) $q['id']; }, $quizzes ) );
		$pass_by_quiz = array();
		foreach ( $quizzes as $quiz ) {
			$pass_by_quiz[ (int) $quiz['id'] ] = (float) ( $quiz['pass_percent'] ?? 70 );
		}
		$rows = $wpdb->get_results( "SELECT user_id, quiz_id, score_percent, status FROM {$attempts_table} WHERE user_id IN ({$user_list}) AND quiz_id IN ({$quiz_list}) ORDER BY created_at ASC, id ASC" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$grouped = array();
		foreach ( (array) $rows as $row ) {
			$attempted[ (int) $row->user_id ] = true;
			$status = (string) ( $row->status ?? 'graded' );
			if ( 'graded' === $status || '' === $status ) {
				$grouped[ $row->user_id . ':' . $row->quiz_id ][] = (float) $row->score_percent;
			}
		}
		$mode = self::quiz_grade_mode();
		foreach ( $grouped as $key => $scores ) {
			$parts  = explode( ':', $key );
			$quiz_id = (int) $parts[1];
			$final  = self::final_grade( $scores, $mode );
			if ( null !== $final ) {
				$finals[ $key ] = array(
					'score'    => $final,
					'passed'   => $final >= ( $pass_by_quiz[ $quiz_id ] ?? 70 ),
					'attempts' => count( $scores ),
				);
			}
		}
		return array( 'finals' => $finals, 'attempted' => $attempted );
	}

	/** Class average of final quiz grades for one quiz column. */
	public static function quiz_column_average( $quiz ) {
		global $wpdb;
		$attempts_table = SV_DB::table( 'quiz_attempts' );
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT user_id, score_percent, status FROM {$attempts_table} WHERE quiz_id = %d ORDER BY created_at ASC, id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			(int) $quiz['id']
		) );
		$grouped = array();
		foreach ( (array) $rows as $row ) {
			$status = (string) ( $row->status ?? 'graded' );
			if ( 'graded' === $status || '' === $status ) {
				$grouped[ (int) $row->user_id ][] = (float) $row->score_percent;
			}
		}
		$finals = array();
		foreach ( $grouped as $scores ) {
			$final = self::final_grade( $scores, self::quiz_grade_mode() );
			if ( null !== $final ) {
				$finals[] = $final;
			}
		}
		return $finals ? round( array_sum( $finals ) / count( $finals ), 1 ) : null;
	}

	/**
	 * One student's grades in one course (student view + dashboard).
	 *
	 * @return array{overall:?float,letter:string,passed:?bool,items:array}
	 *               items: list of array(title, type, score, passed)
	 */
	public static function student_course_grades( $user_id, $course_id ) {
		$quizzes = self::gradebook_quizzes( $course_id );
		$assign  = self::gradebook_assignments( $course_id );
		$quiz_data = self::quiz_finals( array( (int) $user_id ), $quizzes );
		$items   = array();
		$graded  = array();
		foreach ( $quizzes as $quiz ) {
			$key   = (int) $user_id . ':' . $quiz['id'];
			$final = $quiz_data['finals'][ $key ] ?? null;
			$items[] = array(
				'title'  => $quiz['title'],
				'type'   => 'quiz',
				'score'  => $final ? $final['score'] : null,
				'passed' => $final ? $final['passed'] : null,
			);
			if ( $final ) {
				$graded[] = $final['score'];
			}
		}
		$assign_scores = $assign['scores'][ (int) $user_id ] ?? array();
		foreach ( $assign['columns'] as $column ) {
			$entry = $assign_scores[ $column['id'] ] ?? null;
			$items[] = array(
				'title'  => $column['title'],
				'type'   => 'assignment',
				'score'  => $entry ? $entry['score'] : null,
				'passed' => $entry ? $entry['passed'] : null,
			);
			if ( $entry && null !== $entry['score'] ) {
				$graded[] = (float) $entry['score'];
			}
		}
		$overall = $graded ? round( array_sum( $graded ) / count( $graded ), 1 ) : null;
		return array(
			'overall' => $overall,
			'letter'  => self::letter_grade( $overall ),
			'passed'  => null === $overall ? null : $overall >= self::passing_percent(),
			'items'   => $items,
		);
	}

	/** [sv_my_grades] — the logged-in student's grades per course. */
	public static function shortcode_my_grades( $atts ) {
		if ( ! is_user_logged_in() || ! self::show_grades_to_students() ) {
			return '';
		}
		$user_id     = get_current_user_id();
		$enrollments = SV_Enrollment::my_courses( $user_id );
		if ( empty( $enrollments ) ) {
			return '';
		}
		$passing = self::passing_percent();
		ob_start();
		?>
		<div class="sv-lms sv-my-grades">
			<h2 class="sv-dashboard__title"><?php esc_html_e( 'My grades', 'skillzversity-lms' ); ?></h2>
			<?php foreach ( $enrollments as $enrollment ) : ?>
				<?php
				$course_id = (int) $enrollment->course_id;
				$course    = get_post( $course_id );
				if ( ! $course ) {
					continue;
				}
				$grades = self::student_course_grades( $user_id, $course_id );
				if ( empty( $grades['items'] ) ) {
					continue;
				}
				?>
				<div class="sv-my-grades__course" style="margin-bottom:22px">
					<h3 style="margin-bottom:6px"><?php echo esc_html( $course->post_title ); ?>
						<?php if ( null !== $grades['overall'] ) : ?>
							<span class="sv-muted">— <?php echo esc_html( $grades['overall'] ); ?>%<?php echo $grades['letter'] ? ' (' . esc_html( $grades['letter'] ) . ')' : ''; ?></span>
							<span class="sv-badge <?php echo $grades['passed'] ? 'sv-badge--pass' : 'sv-badge--fail'; ?>" style="font-weight:700;color:<?php echo $grades['passed'] ? '#0b7a55' : '#d92d20'; ?>"><?php echo $grades['passed'] ? esc_html__( 'Pass', 'skillzversity-lms' ) : esc_html__( 'Fail', 'skillzversity-lms' ); ?></span>
							<span class="sv-muted"><?php echo esc_html( sprintf( __( 'passing %s%%', 'skillzversity-lms' ), rtrim( rtrim( number_format( $passing, 1 ), '0' ), '.' ) ) ); ?></span>
						<?php else : ?>
							<span class="sv-muted">— <?php esc_html_e( 'no graded work yet', 'skillzversity-lms' ); ?></span>
						<?php endif; ?>
					</h3>
					<table class="sv-my-grades__table" style="width:100%;border-collapse:collapse">
						<thead><tr>
							<th style="text-align:left;padding:6px 8px;border-bottom:1px solid #e2e8f0"><?php esc_html_e( 'Assessment', 'skillzversity-lms' ); ?></th>
							<th style="text-align:left;padding:6px 8px;border-bottom:1px solid #e2e8f0"><?php esc_html_e( 'Type', 'skillzversity-lms' ); ?></th>
							<th style="text-align:left;padding:6px 8px;border-bottom:1px solid #e2e8f0"><?php esc_html_e( 'Grade', 'skillzversity-lms' ); ?></th>
							<th style="text-align:left;padding:6px 8px;border-bottom:1px solid #e2e8f0"><?php esc_html_e( 'Result', 'skillzversity-lms' ); ?></th>
						</tr></thead>
						<tbody>
						<?php foreach ( $grades['items'] as $item ) : ?>
							<tr>
								<td style="padding:6px 8px;border-bottom:1px solid #f1f5f9"><?php echo esc_html( $item['title'] ); ?></td>
								<td style="padding:6px 8px;border-bottom:1px solid #f1f5f9"><?php echo esc_html( 'quiz' === $item['type'] ? __( 'Quiz', 'skillzversity-lms' ) : __( 'Assignment', 'skillzversity-lms' ) ); ?></td>
								<td style="padding:6px 8px;border-bottom:1px solid #f1f5f9"><?php echo null === $item['score'] ? '—' : esc_html( $item['score'] . '%' ); ?></td>
								<td style="padding:6px 8px;border-bottom:1px solid #f1f5f9"><?php echo null === $item['passed'] ? '—' : ( $item['passed'] ? esc_html__( 'Passed', 'skillzversity-lms' ) : esc_html__( 'Not passed', 'skillzversity-lms' ) ); ?></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
		return ob_get_clean();
	}

	/** Append My Grades to the student dashboard sections. */
	public static function dashboard_sections( $sections ) {
		// The sv_dashboard_sections filter chain carries an HTML string;
		// returning an array made downstream contributors print "Array".
		$html = is_array( $sections ) ? implode( '', array_map( 'strval', $sections ) ) : (string) $sections;
		$grades = self::shortcode_my_grades( array() );
		if ( '' !== $grades ) {
			$html .= $grades;
		}
		return $html;
	}

	public static function page_gradebook() {
		if ( ! current_user_can( 'sv_view_learning_reports' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		if ( ! self::gradebook_enabled() ) {
			echo '<div class="wrap sv-p2"><h1>' . esc_html__( 'Gradebook', 'skillzversity-lms' ) . '</h1><p class="notice notice-warning">' . esc_html__( 'The gradebook is disabled. Enable it under Skillzversity LMS → Settings → Gradebook.', 'skillzversity-lms' ) . '</p></div>';
			return;
		}
		$courses   = self::gradebook_courses();
		$course_id = isset( $_GET['course_id'] ) ? absint( $_GET['course_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! $course_id && $courses ) {
			$course_id = $courses[0]->ID;
		}
		$page = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		?>
		<div class="wrap sv-p2">
			<h1><?php esc_html_e( 'Gradebook', 'skillzversity-lms' ); ?></h1>
			<?php if ( empty( $courses ) ) : ?>
				<p><?php esc_html_e( 'No courses available to grade. Instructors see only their own courses here.', 'skillzversity-lms' ); ?></p>
			<?php else : ?>
				<form method="get" action="">
					<input type="hidden" name="page" value="sv-p2-gradebook">
					<label><?php esc_html_e( 'Course', 'skillzversity-lms' ); ?>
						<select name="course_id">
							<?php foreach ( $courses as $course ) : ?>
								<option value="<?php echo esc_attr( $course->ID ); ?>" <?php selected( $course_id, $course->ID ); ?>><?php echo esc_html( $course->post_title ); ?></option>
							<?php endforeach; ?>
						</select>
					</label>
					<?php submit_button( __( 'Show gradebook', 'skillzversity-lms' ), 'secondary', 'submit', false ); ?>
					<?php if ( $course_id && self::can_grade_course( $course_id ) ) : ?>
						<a class="button" href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'sv_p2_export_gradebook', 'course_id' => $course_id ), admin_url( 'admin-post.php' ) ), 'sv_p2_export_gradebook' ) ); ?>"><?php esc_html_e( 'Export CSV', 'skillzversity-lms' ); ?></a>
					<?php endif; ?>
				</form>

				<?php if ( $course_id && ! self::can_grade_course( $course_id ) ) : ?>
					<p class="notice notice-error"><?php esc_html_e( 'You can only view gradebooks for your own courses.', 'skillzversity-lms' ); ?></p>
				<?php elseif ( $course_id ) : ?>
					<?php
					$data  = self::gradebook_rows( $course_id, $page );
					$pages = (int) ceil( $data['total'] / self::PER_PAGE );
					// Column averages across the whole course (final grades).
					$col_avg = array();
					foreach ( $data['quizzes'] as $quiz ) {
						$col_avg[ $quiz['id'] ] = self::quiz_column_average( $quiz );
					}
					$passing = self::passing_percent();
					?>
					<p><?php echo esc_html( sprintf( __( '%1$d enrolled student(s). Quiz grades use the %2$s; assignment grades use the %3$s. Passing is %4$s%%.', 'skillzversity-lms' ), $data['total'], self::grade_mode_label( self::quiz_grade_mode() ), self::grade_mode_label( self::assignment_grade_mode() ), rtrim( rtrim( number_format( $passing, 1 ), '0' ), '.' ) ) ); ?>
					<?php if ( empty( $data['quizzes'] ) && empty( $data['assignments'] ) ) : ?><?php esc_html_e( 'This course has no quizzes or assignments yet, so the gradebook tracks progress and completion.', 'skillzversity-lms' ); ?><?php endif; ?></p>
					<div style="overflow-x:auto">
					<table class="widefat striped">
						<thead><tr>
							<th><?php esc_html_e( 'Student', 'skillzversity-lms' ); ?></th>
							<th><?php esc_html_e( 'Progress', 'skillzversity-lms' ); ?></th>
							<?php foreach ( $data['quizzes'] as $quiz ) : ?>
								<th><?php echo esc_html( $quiz['title'] ); ?><br><span class="description"><?php echo esc_html( sprintf( __( 'pass %d%%', 'skillzversity-lms' ), $quiz['pass_percent'] ) ); ?></span></th>
							<?php endforeach; ?>
							<?php foreach ( $data['assignments'] as $assignment ) : ?>
								<th><?php echo esc_html( $assignment['title'] ); ?><br><span class="description"><?php esc_html_e( 'assignment', 'skillzversity-lms' ); ?></span></th>
							<?php endforeach; ?>
							<th><?php esc_html_e( 'Overall', 'skillzversity-lms' ); ?></th>
							<th><?php esc_html_e( 'Grade', 'skillzversity-lms' ); ?></th>
							<th><?php esc_html_e( 'Result', 'skillzversity-lms' ); ?></th>
						</tr></thead>
						<tbody>
						<?php if ( empty( $data['rows'] ) ) : ?>
							<tr><td colspan="99"><?php esc_html_e( 'No enrolled students yet.', 'skillzversity-lms' ); ?></td></tr>
						<?php endif; ?>
						<?php foreach ( $data['rows'] as $row ) : ?>
							<tr>
								<td><strong><?php echo esc_html( $row['name'] ); ?></strong><br><span class="description"><?php echo esc_html( $row['email'] ); ?></span></td>
								<td><?php echo esc_html( $row['progress'] ); ?>%</td>
								<?php foreach ( $data['quizzes'] as $quiz ) : ?>
									<?php $score = $row['quiz_scores'][ $quiz['id'] ]; ?>
									<td><?php echo null === $score ? '—' : esc_html( $score['score'] . '%' . ( $score['passed'] ? ' ✓' : ' ✗' ) ); ?></td>
								<?php endforeach; ?>
								<?php foreach ( $data['assignments'] as $assignment ) : ?>
									<?php $entry = $row['assign_scores'][ $assignment['id'] ] ?? null; ?>
									<td><?php
									if ( null === $entry ) {
										echo '—';
									} elseif ( null === $entry['score'] ) {
										esc_html_e( 'Submitted', 'skillzversity-lms' );
									} else {
										echo esc_html( $entry['score'] . ( $assignment['lesson'] ? '%' : '' ) . ( null === $entry['passed'] ? '' : ( $entry['passed'] ? ' ✓' : ' ✗' ) ) );
									}
									?></td>
								<?php endforeach; ?>
								<td><?php echo null === $row['overall'] ? '—' : esc_html( $row['overall'] . '%' ); ?></td>
								<td><?php echo '' === $row['letter'] ? '—' : esc_html( $row['letter'] ); ?></td>
								<td><?php
								if ( null === $row['passed'] ) {
									echo esc_html( $row['status'] );
								} elseif ( $row['passed'] ) {
									echo '<span style="display:inline-block;padding:2px 10px;border-radius:999px;background:#dcfce7;color:#166534;font-weight:700">' . esc_html__( 'Pass', 'skillzversity-lms' ) . '</span>';
								} else {
									echo '<span style="display:inline-block;padding:2px 10px;border-radius:999px;background:#fee2e2;color:#991b1b;font-weight:700">' . esc_html__( 'Fail', 'skillzversity-lms' ) . '</span>';
								}
								?></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
						<?php if ( $data['quizzes'] ) : ?>
						<tfoot><tr>
							<th><?php esc_html_e( 'Class average (final grades)', 'skillzversity-lms' ); ?></th>
							<th></th>
							<?php foreach ( $data['quizzes'] as $quiz ) : ?>
								<th><?php echo null === $col_avg[ $quiz['id'] ] ? '—' : esc_html( $col_avg[ $quiz['id'] ] . '%' ); ?></th>
							<?php endforeach; ?>
							<?php foreach ( $data['assignments'] as $assignment ) : ?><th></th><?php endforeach; ?>
							<th></th><th></th><th></th>
						</tr></tfoot>
						<?php endif; ?>
					</table>
					</div>
					<?php if ( $pages > 1 ) : ?>
						<p class="tablenav"><span class="tablenav-pages">
						<?php
						echo wp_kses_post( paginate_links( array(
							'base'    => add_query_arg( 'paged', '%#%' ),
							'format'  => '',
							'current' => $page,
							'total'   => $pages,
						) ) );
						?>
						</span></p>
					<?php endif; ?>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	public static function handle_export_gradebook() {
		if ( ! current_user_can( 'sv_view_learning_reports' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		if ( ! self::gradebook_enabled() ) {
			wp_die( esc_html__( 'The gradebook is disabled.', 'skillzversity-lms' ) );
		}
		if ( ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'sv_p2_export_gradebook' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			wp_die( esc_html__( 'Security check failed.', 'skillzversity-lms' ) );
		}
		$course_id = isset( $_GET['course_id'] ) ? absint( $_GET['course_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! $course_id || ! self::can_grade_course( $course_id ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="sv-gradebook-' . sanitize_file_name( get_post_field( 'post_name', $course_id ) ) . '.csv"' );
		$stream = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		self::stream_gradebook_csv( $course_id, $stream );
		fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}

	/** Stream the full gradebook CSV in student batches. */
	public static function stream_gradebook_csv( $course_id, $stream ) {
		$first = self::gradebook_rows( $course_id, 1, 1 );
		$header = array( 'student_name', 'student_email', 'progress_percent' );
		foreach ( $first['quizzes'] as $quiz ) {
			$header[] = 'quiz: ' . $quiz['title'];
		}
		foreach ( $first['assignments'] as $assignment ) {
			$header[] = 'assignment: ' . $assignment['title'];
		}
		$header[] = 'overall_percent';
		$header[] = 'letter_grade';
		$header[] = 'pass_fail';
		$header[] = 'status';
		fputcsv( $stream, $header );
		$page = 1;
		do {
			$data = self::gradebook_rows( $course_id, $page, 200 );
			foreach ( $data['rows'] as $row ) {
				$line = array( $row['name'], $row['email'], $row['progress'] );
				foreach ( $data['quizzes'] as $quiz ) {
					$score  = $row['quiz_scores'][ $quiz['id'] ];
					$line[] = null === $score ? '' : $score['score'];
				}
				foreach ( $data['assignments'] as $assignment ) {
					$entry  = $row['assign_scores'][ $assignment['id'] ] ?? null;
					$line[] = ( $entry && null !== $entry['score'] ) ? $entry['score'] : '';
				}
				$line[] = null === $row['overall'] ? '' : $row['overall'];
				$line[] = $row['letter'];
				$line[] = null === $row['passed'] ? '' : ( $row['passed'] ? 'Pass' : 'Fail' );
				$line[] = $row['status'];
				fputcsv( $stream, $line );
			}
			$page++;
		} while ( ( $page - 1 ) * 200 < $data['total'] );
	}
}
