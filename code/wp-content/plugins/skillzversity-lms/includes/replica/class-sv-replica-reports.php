<?php
/**
 * Skillzversity LMS — Tutor-style admin replica: Reports (segment 13).
 *
 * Tabs: Overview / Subscriptions / Courses / Reviews / Sales / Students,
 * with course and student detail views. All aggregates are transient
 * cached (10 min, keyed by range + metric + instructor scope) and built
 * from indexed GROUP BY queries or a single cached Woo order scan.
 *
 * Data definitions (documented choices):
 *  - Review statuses: the Phase 2 reviews API stores approved/pending/
 *    hidden. Tutor's Published maps to `approved`, Unpublished to
 *    `pending`. Course rating aggregates live in post meta _sv_rating /
 *    _sv_rating_count, refreshed from SV_P2_Reviews::aggregate().
 *  - Admin revenue = live gateway revenue: order totals on paid
 *    Woo orders (completed/processing/refunded) in range, net of
 *    Woo refund objects (partial refunds netted). Migrated Tutor
 *    records (created_via sv-tutor-import / tutor-legacy) are NOT
 *    cash revenue: they are totalled separately as "Migrated
 *    records (not cash)" and excluded from every revenue figure.
 *    Per-course revenue is net of the refund share allocated by
 *    line-item totals; unmapped live products and order-level
 *    charges (tax/shipping/fees) are tracked so the headline
 *    reconciles to WooCommerce order totals minus refunds.
 *  - Instructor scope: stats/charts/tables cover only their courses.
 *    Their earning series is their commission ledger (sv_earnings,
 *    available+pending); refunds are reversed ledger rows; discounts
 *    are order discounts on orders containing their courses.
 *  - Overview stat cards are lifetime totals; the chart and the
 *    "most popular / last enrolled / recent / new" tables honour the
 *    selected date range.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_Replica_Reports {

	const PER_PAGE  = 20;
	const CACHE_TTL = 600;

	public static function register() {
		add_action( 'wp_ajax_svr_report_series', array( __CLASS__, 'ajax_series' ) );
		add_action( 'wp_ajax_svr_review_status', array( __CLASS__, 'ajax_review_status' ) );
		add_action( 'wp_ajax_svr_review_delete', array( __CLASS__, 'ajax_review_delete' ) );
		add_action( 'wp_ajax_svr_student_toggle_item', array( __CLASS__, 'ajax_toggle_item' ) );
		add_action( 'wp_ajax_svr_student_reset_progress', array( __CLASS__, 'ajax_reset_progress' ) );
		add_action( 'sv_user_enrolled', array( __CLASS__, 'bump_cache' ) );
		add_action( 'sv_course_completed', array( __CLASS__, 'bump_cache' ) );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'bump_cache' ) );
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'bump_cache' ) );
		add_action( 'woocommerce_order_status_refunded', array( __CLASS__, 'bump_cache' ) );
	}

	public static function bump_cache() {
		update_option( 'svr_rep_cache_version', (int) get_option( 'svr_rep_cache_version', 1 ) + 1, false );
	}

	// ---------------------------------------------------------------------
	// Shared helpers (also used by Gradebook / Instructors)
	// ---------------------------------------------------------------------

	/** Visible course IDs for the current user: null = all (admin). */
	public static function scope_ids() {
		return SV_Replica_Core::visible_course_ids();
	}

	public static function scope_key() {
		$scope = self::scope_ids();
		return null === $scope ? 'all' : 'u' . get_current_user_id();
	}

	/** SQL fragment restricting a course_id column to scope ('' when admin). */
	public static function scope_sql( $column = 'course_id' ) {
		$scope = self::scope_ids();
		if ( null === $scope ) {
			return '';
		}
		if ( empty( $scope ) ) {
			return ' AND 1=0';
		}
		return ' AND ' . $column . ' IN (' . implode( ',', array_map( 'intval', $scope ) ) . ')';
	}

	private static function cached( $name, $producer ) {
		$version = (int) get_option( 'svr_rep_cache_version', 1 );
		$key     = 'svr_rep_' . $version . '_' . md5( $name );
		$value   = get_transient( $key );
		if ( false === $value ) {
			$value = call_user_func( $producer );
			set_transient( $key, $value, self::CACHE_TTL );
		}
		return $value;
	}

	/** Resolve the shared date range. Returns from/to/preset/label/days. */
	public static function current_range() {
		$preset = isset( $_GET['range'] ) ? sanitize_key( wp_unslash( $_GET['range'] ) ) : '30'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$today  = current_time( 'Y-m-d' );
		if ( 'custom' === $preset ) {
			$from  = isset( $_GET['from'] ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$to    = isset( $_GET['to'] ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$valid = static function ( $d ) {
				$dt = DateTime::createFromFormat( 'Y-m-d', (string) $d );
				return $dt && $dt->format( 'Y-m-d' ) === $d;
			};
			if ( $valid( $from ) && $valid( $to ) && $from <= $to ) {
				$days = (int) ( ( strtotime( $to ) - strtotime( $from ) ) / DAY_IN_SECONDS ) + 1;
				return array( 'from' => $from, 'to' => $to, 'preset' => 'custom', 'label' => $from . ' → ' . $to, 'days' => $days );
			}
			$preset = '30';
		}
		$days = in_array( $preset, array( '7', '30', '90', '365' ), true ) ? (int) $preset : 30;
		$from = gmdate( 'Y-m-d', strtotime( $today . ' -' . ( $days - 1 ) . ' days' ) );
		return array(
			'from'   => $from,
			'to'     => $today,
			'preset' => (string) $days,
			'label'  => sprintf( __( 'Last %d Days', 'skillzversity-lms' ), $days ),
			'days'   => $days,
		);
	}

	/** Range from explicit params (AJAX), same rules as current_range(). */
	public static function range_from_params( $preset, $from, $to ) {
		$today = current_time( 'Y-m-d' );
		$valid = static function ( $d ) {
			$dt = DateTime::createFromFormat( 'Y-m-d', (string) $d );
			return $dt && $dt->format( 'Y-m-d' ) === $d;
		};
		if ( 'custom' === $preset && $valid( $from ) && $valid( $to ) && $from <= $to ) {
			return array( 'from' => $from, 'to' => $to, 'preset' => 'custom', 'days' => (int) ( ( strtotime( $to ) - strtotime( $from ) ) / DAY_IN_SECONDS ) + 1 );
		}
		$days = in_array( (string) $preset, array( '7', '30', '90', '365' ), true ) ? (int) $preset : 30;
		return array(
			'from'   => gmdate( 'Y-m-d', strtotime( $today . ' -' . ( $days - 1 ) . ' days' ) ),
			'to'     => $today,
			'preset' => (string) $days,
			'days'   => $days,
		);
	}

	/** GET params that carry the range (for tab/detail links). */
	public static function range_query_args( $range ) {
		$args = array( 'range' => $range['preset'] );
		if ( 'custom' === $range['preset'] ) {
			$args['from'] = $range['from'];
			$args['to']   = $range['to'];
		}
		return $args;
	}

	/** Shared date-range picker (GET form). $hidden: extra hidden fields. */
	public static function range_picker( $range, $hidden = array() ) {
		?>
		<form method="get" class="svr-range-form" data-svr-range-form>
			<input type="hidden" name="page" value="sv-reports">
			<?php foreach ( $hidden as $k => $v ) : ?>
				<input type="hidden" name="<?php echo esc_attr( $k ); ?>" value="<?php echo esc_attr( $v ); ?>">
			<?php endforeach; ?>
			<label class="svr-range-label"><?php esc_html_e( 'Date range', 'skillzversity-lms' ); ?>
				<select name="range" class="sv-rp__select" data-svr-range-select>
					<?php
					$presets = array(
						'7'      => __( 'Last 7 Days', 'skillzversity-lms' ),
						'30'     => __( 'Last 30 Days', 'skillzversity-lms' ),
						'90'     => __( 'Last 90 Days', 'skillzversity-lms' ),
						'365'    => __( 'Last 365 Days', 'skillzversity-lms' ),
						'custom' => __( 'Custom', 'skillzversity-lms' ),
					);
					foreach ( $presets as $value => $label ) {
						echo '<option value="' . esc_attr( $value ) . '"' . selected( $range['preset'], $value, false ) . '>' . esc_html( $label ) . '</option>';
					}
					?>
				</select>
			</label>
			<span class="svr-range-custom" data-svr-range-custom <?php echo 'custom' === $range['preset'] ? '' : 'hidden'; ?>>
				<input type="date" name="from" class="sv-rp__input" value="<?php echo esc_attr( $range['from'] ); ?>" aria-label="<?php esc_attr_e( 'From', 'skillzversity-lms' ); ?>">
				<input type="date" name="to" class="sv-rp__input" value="<?php echo esc_attr( $range['to'] ); ?>" aria-label="<?php esc_attr_e( 'To', 'skillzversity-lms' ); ?>">
				<button type="submit" class="sv-rp__btn sv-rp__btn--primary"><?php esc_html_e( 'Apply', 'skillzversity-lms' ); ?></button>
			</span>
		</form>
		<?php
	}

	/** Star rating HTML (full/empty stars). */
	public static function stars( $rating ) {
		$rating = max( 0, min( 5, (float) $rating ) );
		$full   = (int) round( $rating );
		$html   = '<span class="sv-rp__stars" aria-label="' . esc_attr( sprintf( __( '%s out of 5 stars', 'skillzversity-lms' ), number_format_i18n( $rating, 1 ) ) ) . '">';
		for ( $i = 1; $i <= 5; $i++ ) {
			$html .= $i <= $full ? '★' : '<span class="is-empty">★</span>';
		}
		return $html . '</span>';
	}

	/** Scoped course posts (publish + draft), title ASC. */
	public static function scoped_courses( $statuses = array( 'publish', 'draft' ) ) {
		$args = array(
			'post_type'      => 'sv_course',
			'post_status'    => $statuses,
			'posts_per_page' => -1,
			'orderby'        => 'title',
			'order'          => 'ASC',
		);
		$scope = self::scope_ids();
		if ( null !== $scope ) {
			$args['post__in'] = $scope ? $scope : array( 0 );
		}
		return get_posts( $args );
	}

	/** Batch user lookup: id => WP_User. */
	public static function users_map( $ids ) {
		$ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $ids ) ) ) );
		if ( ! $ids ) {
			return array();
		}
		$map = array();
		foreach ( get_users( array( 'include' => $ids, 'fields' => 'all' ) ) as $user ) {
			$map[ $user->ID ] = $user;
		}
		return $map;
	}

	public static function user_name( $map, $id ) {
		return isset( $map[ $id ] ) ? $map[ $id ]->display_name : sprintf( __( 'User #%d', 'skillzversity-lms' ), (int) $id );
	}

	/** Batch course titles: id => title. */
	public static function course_titles( $ids ) {
		$ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $ids ) ) ) );
		$map = array();
		if ( ! $ids ) {
			return $map;
		}
		foreach ( get_posts( array( 'post_type' => 'sv_course', 'post_status' => 'any', 'posts_per_page' => -1, 'post__in' => $ids, 'fields' => 'all' ) ) as $post ) {
			$map[ $post->ID ] = $post->post_title;
		}
		return $map;
	}

	/** Batch approved-review aggregates: course_id => [avg, count]. */
	public static function rating_map( $course_ids ) {
		global $wpdb;
		$course_ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $course_ids ) ) ) );
		$map        = array();
		if ( ! $course_ids ) {
			return $map;
		}
		$table = SV_DB::table( 'reviews' );
		$rows  = $wpdb->get_results( "SELECT course_id, AVG(rating) AS avg_rating, COUNT(*) AS cnt FROM {$table} WHERE status = 'approved' AND course_id IN (" . implode( ',', $course_ids ) . ') GROUP BY course_id' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( (array) $rows as $row ) {
			$map[ (int) $row->course_id ] = array( 'avg' => round( (float) $row->avg_rating, 1 ), 'count' => (int) $row->cnt );
		}
		return $map;
	}

	/** Refresh the _sv_rating post meta aggregates for one course. */
	public static function sync_rating_meta( $course_id ) {
		$agg = class_exists( 'SV_P2_Reviews' ) ? SV_P2_Reviews::aggregate( $course_id ) : array( 'average' => 0, 'count' => 0 );
		update_post_meta( $course_id, '_sv_rating', $agg['average'] );
		update_post_meta( $course_id, '_sv_rating_count', $agg['count'] );
		return $agg;
	}

	private static function page_url( $args ) {
		return add_query_arg( array_merge( array( 'page' => 'sv-reports' ), $args ), admin_url( 'admin.php' ) );
	}

	// ---------------------------------------------------------------------
	// Page shell
	// ---------------------------------------------------------------------

	public static function page_reports() {
		if ( ! current_user_can( 'sv_view_financial_reports' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		$tab   = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$range = self::current_range();
		$tabs  = array(
			'overview'      => __( 'Overview', 'skillzversity-lms' ),
			'subscriptions' => __( 'Subscriptions', 'skillzversity-lms' ),
			'courses'       => __( 'Courses', 'skillzversity-lms' ),
			'reviews'       => __( 'Reviews', 'skillzversity-lms' ),
			'sales'         => __( 'Sales', 'skillzversity-lms' ),
			'students'      => __( 'Students', 'skillzversity-lms' ),
		);
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'overview';
		}

		SV_Replica_Core::page_open( __( 'Reports', 'skillzversity-lms' ) );
		echo '<p class="svr-breadcrumb">' . esc_html__( 'LMS Reports', 'skillzversity-lms' ) . ' / ' . esc_html( $tabs[ $tab ] ) . '</p>';
		echo '<nav class="sv-rp__tabs" aria-label="' . esc_attr__( 'Report tabs', 'skillzversity-lms' ) . '">';
		foreach ( $tabs as $key => $label ) {
			$url = self::page_url( array_merge( array( 'tab' => $key ), self::range_query_args( $range ) ) );
			echo '<a class="sv-rp__tab' . ( $key === $tab ? ' is-active' : '' ) . '" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';

		$course_id  = isset( $_GET['course_id'] ) ? absint( wp_unslash( $_GET['course_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$student_id = isset( $_GET['student_id'] ) ? absint( wp_unslash( $_GET['student_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		switch ( $tab ) {
			case 'subscriptions':
				self::tab_subscriptions( $range );
				break;
			case 'courses':
				if ( $course_id ) {
					self::course_detail( $course_id, $range );
				} else {
					self::tab_courses( $range );
				}
				break;
			case 'reviews':
				self::tab_reviews( $range );
				break;
			case 'sales':
				self::tab_sales( $range );
				break;
			case 'students':
				if ( $student_id ) {
					self::student_detail( $student_id, $range );
				} else {
					self::tab_students( $range );
				}
				break;
			default:
				self::tab_overview( $range );
		}
		SV_Replica_Core::page_close();
	}

	private static function chart_card( $range, $metrics, $default_metric, $course_id = 0 ) {
		$series = self::series( $default_metric, $range, $course_id );
		$total  = array_sum( array_map( static function ( $p ) { return (float) $p[1]; }, $series ) );
		$is_money = in_array( $default_metric, array( 'earning', 'refund', 'discount' ), true );
		?>
		<div class="sv-rp__card svr-chart-card" data-svr-chart data-course-id="<?php echo (int) $course_id; ?>" data-range="<?php echo esc_attr( $range['preset'] ); ?>" data-from="<?php echo esc_attr( $range['from'] ); ?>" data-to="<?php echo esc_attr( $range['to'] ); ?>">
			<div class="svr-chart-head">
				<div class="sv-rp__metric-toggles" role="tablist" aria-label="<?php esc_attr_e( 'Chart metric', 'skillzversity-lms' ); ?>">
					<?php foreach ( $metrics as $key => $label ) : ?>
						<button type="button" class="sv-rp__metric-toggle<?php echo $key === $default_metric ? ' is-active' : ''; ?>" data-svr-metric="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></button>
					<?php endforeach; ?>
				</div>
				<div class="svr-chart-total"><span data-svr-chart-total><?php echo esc_html( $is_money ? SV_Replica_Core::money( $total ) : number_format_i18n( $total ) ); ?></span></div>
			</div>
			<div data-svr-chart-body><?php echo SV_Replica_Core::line_chart( $series ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core-escaped SVG. ?></div>
		</div>
		<?php
	}

	// ---------------------------------------------------------------------
	// Overview
	// ---------------------------------------------------------------------

	private static function tab_overview( $range ) {
		$stats = self::overview_stats();
		self::range_picker( $range, array( 'tab' => 'overview' ) );
		$cards = array(
			__( 'Published Courses', 'skillzversity-lms' ) => number_format_i18n( $stats['courses'] ),
			__( 'Course Enrolled', 'skillzversity-lms' )   => number_format_i18n( $stats['enrollments'] ),
			__( 'Lessons', 'skillzversity-lms' )           => number_format_i18n( $stats['lessons'] ),
			__( 'Quiz', 'skillzversity-lms' )              => number_format_i18n( $stats['quizzes'] ),
			__( 'Questions', 'skillzversity-lms' )         => number_format_i18n( $stats['questions'] ),
			__( 'Instructors', 'skillzversity-lms' )       => number_format_i18n( $stats['instructors'] ),
			__( 'Students', 'skillzversity-lms' )          => number_format_i18n( $stats['students'] ),
		);
		echo '<div class="sv-rp__stats">';
		foreach ( $cards as $label => $value ) {
			echo '<div class="sv-rp__stat"><div class="sv-rp__stat-label">' . esc_html( $label ) . '</div><div class="sv-rp__stat-value">' . esc_html( $value ) . '</div></div>';
		}
		echo '</div>';

		SV_Replica_Core::card_open( __( 'Earning graph', 'skillzversity-lms' ) );
		self::chart_card( $range, array(
			'earning'  => __( 'Total Earning', 'skillzversity-lms' ),
			'enrolled' => __( 'Course Enrolled', 'skillzversity-lms' ),
			'refund'   => __( 'Total Refund', 'skillzversity-lms' ),
			'discount' => __( 'Total Discount', 'skillzversity-lms' ),
		), 'earning' );
		SV_Replica_Core::card_close();
		echo '<p class="description">' . esc_html__( 'Earning is live gateway revenue net of refunds. Migrated Tutor records (not cash) are excluded — see the Sales tab for the split.', 'skillzversity-lms' ) . '</p>';

		echo '<div class="sv-rp__grid sv-rp__grid--even">';
		// Most popular courses.
		echo '<div>';
		SV_Replica_Core::card_open( __( 'Most popular courses', 'skillzversity-lms' ) );
		$popular = self::popular_courses( $range, 5 );
		if ( ! $popular ) {
			SV_Replica_Core::empty_state();
		} else {
			SV_Replica_Core::table_open( array( 'course' => array( __( 'Course', 'skillzversity-lms' ), false ), 'students' => array( __( 'Students', 'skillzversity-lms' ), false ) ), '', 'desc', false );
			foreach ( $popular as $row ) {
				echo '<tr><td><a href="' . esc_url( self::page_url( array_merge( array( 'tab' => 'courses', 'course_id' => $row['course_id'] ), self::range_query_args( $range ) ) ) ) . '">' . esc_html( $row['title'] ) . '</a></td><td>' . esc_html( number_format_i18n( $row['students'] ) ) . '</td></tr>';
			}
			SV_Replica_Core::table_close();
		}
		SV_Replica_Core::card_close();
		echo '</div>';

		// Last enrolled courses.
		echo '<div>';
		SV_Replica_Core::card_open( __( 'Last enrolled courses', 'skillzversity-lms' ) );
		$last = self::last_enrolled_courses( $range, 5 );
		if ( ! $last ) {
			SV_Replica_Core::empty_state();
		} else {
			SV_Replica_Core::table_open( array( 'course' => array( __( 'Course', 'skillzversity-lms' ), false ), 'date' => array( __( 'Last enrolled', 'skillzversity-lms' ), false ) ), '', 'desc', false );
			foreach ( $last as $row ) {
				echo '<tr><td><a href="' . esc_url( self::page_url( array_merge( array( 'tab' => 'courses', 'course_id' => $row['course_id'] ), self::range_query_args( $range ) ) ) ) . '">' . esc_html( $row['title'] ) . '</a></td><td>' . esc_html( SV_Replica_Core::date_fmt( $row['last_at'] ) ) . '</td></tr>';
			}
			SV_Replica_Core::table_close();
		}
		SV_Replica_Core::card_close();
		echo '</div>';
		echo '</div>';

		// Recent reviews.
		SV_Replica_Core::card_open( __( 'Recent Reviews', 'skillzversity-lms' ) );
		$reviews = self::recent_reviews( $range, 5 );
		if ( ! $reviews ) {
			SV_Replica_Core::empty_state();
		} else {
			SV_Replica_Core::table_open( array(
				'student' => array( __( 'Student', 'skillzversity-lms' ), false ),
				'course'  => array( __( 'Course', 'skillzversity-lms' ), false ),
				'rating'  => array( __( 'Rating', 'skillzversity-lms' ), false ),
				'review'  => array( __( 'Review', 'skillzversity-lms' ), false ),
				'date'    => array( __( 'Date', 'skillzversity-lms' ), false ),
				'action'  => array( __( 'Action', 'skillzversity-lms' ), false ),
			), '', 'desc', false );
			foreach ( $reviews as $r ) {
				echo '<tr>';
				echo '<td><span class="sv-rp__person">' . SV_Replica_Core::avatar( $r['user'], 28 ) . '<span class="sv-rp__person-name">' . esc_html( $r['user'] ? $r['user']->display_name : '—' ) . '</span></span></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- avatar() escapes.
				echo '<td>' . esc_html( $r['course_title'] ) . '</td>';
				echo '<td>' . self::stars( $r['rating'] ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- stars() escapes.
				echo '<td>' . esc_html( wp_trim_words( (string) $r['body'], 14, '…' ) ) . '</td>';
				echo '<td>' . esc_html( SV_Replica_Core::date_fmt( $r['created_at'] ) ) . '</td>';
				echo '<td><button type="button" class="sv-rp__btn sv-rp__btn--danger sv-rp__btn--sm" data-svr-action="svr_review_delete" data-id="' . (int) $r['id'] . '" data-confirm="' . esc_attr__( 'Delete this review permanently?', 'skillzversity-lms' ) . '" data-reload="1">' . esc_html__( 'Delete', 'skillzversity-lms' ) . '</button></td>';
				echo '</tr>';
			}
			SV_Replica_Core::table_close();
		}
		SV_Replica_Core::card_close();

		echo '<div class="sv-rp__grid sv-rp__grid--even">';
		echo '<div>';
		SV_Replica_Core::card_open( __( 'New Registered students', 'skillzversity-lms' ) );
		self::new_users_table( self::new_students( $range, 5 ), 'students', $range );
		SV_Replica_Core::card_close();
		echo '</div>';
		echo '<div>';
		SV_Replica_Core::card_open( __( 'New Registered Teachers', 'skillzversity-lms' ) );
		self::new_users_table( self::new_teachers( $range, 5 ), 'teachers', $range );
		SV_Replica_Core::card_close();
		echo '</div>';
		echo '</div>';
	}

	private static function new_users_table( $users, $kind, $range ) {
		if ( ! $users ) {
			SV_Replica_Core::empty_state();
			return;
		}
		SV_Replica_Core::table_open( array(
			'name'  => array( __( 'Name', 'skillzversity-lms' ), false ),
			'email' => array( __( 'Email', 'skillzversity-lms' ), false ),
			'date'  => array( __( 'Registered', 'skillzversity-lms' ), false ),
		), '', 'desc', false );
		foreach ( $users as $user ) {
			$name = esc_html( $user->display_name );
			if ( 'students' === $kind ) {
				$name = '<a href="' . esc_url( self::page_url( array_merge( array( 'tab' => 'students', 'student_id' => $user->ID ), self::range_query_args( $range ) ) ) ) . '">' . $name . '</a>';
			}
			echo '<tr><td><span class="sv-rp__person">' . SV_Replica_Core::avatar( $user, 28 ) . '<span class="sv-rp__person-name">' . $name . '</span></span></td><td>' . esc_html( $user->user_email ) . '</td><td>' . esc_html( SV_Replica_Core::date_fmt( $user->user_registered ) ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- avatar() escapes; $name built with esc_url/esc_html.
		}
		SV_Replica_Core::table_close();
	}

	// ---------------------------------------------------------------------
	// Overview data
	// ---------------------------------------------------------------------

	private static function overview_stats() {
		return self::cached( 'overview_stats|' . self::scope_key(), static function () {
			global $wpdb;
			$scope       = self::scope_ids();
			$enrollments = SV_DB::table( 'enrollments' );
			$scope_sql   = self::scope_sql( 'course_id' );

			$courses = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'sv_course' AND post_status = 'publish'" . ( null === $scope ? '' : ( $scope ? ' AND ID IN (' . implode( ',', array_map( 'intval', $scope ) ) . ')' : ' AND 1=0' ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$enrolled = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$enrollments} WHERE 1=1{$scope_sql}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$students = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT user_id) FROM {$enrollments} WHERE 1=1{$scope_sql}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			if ( null === $scope ) {
				$lessons   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'sv_lesson' AND post_status = 'publish'" );
				$quizzes   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'sv_quiz' AND post_status = 'publish'" );
				$questions = 0;
				foreach ( (array) $wpdb->get_col( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_sv_questions'" ) as $json ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$decoded = json_decode( (string) $json, true );
					if ( is_array( $decoded ) ) {
						$questions += count( $decoded );
					}
				}
				$instructors = class_exists( 'SV_Replica_Instructors' ) ? count( SV_Replica_Instructors::instructor_ids() ) : 0;
			} else {
				$lessons = $quizzes = $questions = 0;
				$instructor_set = array();
				foreach ( $scope as $cid ) {
					$iid = SV_CPT::instructor_id( $cid );
					if ( $iid ) {
						$instructor_set[ $iid ] = true;
					}
					foreach ( SV_CPT::get_curriculum( $cid ) as $topic ) {
						foreach ( $topic['items'] as $item ) {
							if ( 'lesson' === $item['type'] ) {
								$lessons++;
							} elseif ( 'quiz' === $item['type'] ) {
								$quizzes++;
								$questions += count( SV_CPT::get_questions( (int) $item['id'] ) );
							}
						}
					}
				}
				$instructors = count( $instructor_set );
			}

			return array(
				'courses'     => $courses,
				'enrollments' => $enrolled,
				'lessons'     => $lessons,
				'quizzes'     => $quizzes,
				'questions'   => $questions,
				'instructors' => $instructors,
				'students'    => $students,
			);
		} );
	}

	private static function range_where( $column, $range ) {
		global $wpdb;
		return $wpdb->prepare( "{$column} >= %s AND {$column} < %s", $range['from'] . ' 00:00:00', gmdate( 'Y-m-d', strtotime( $range['to'] . ' +1 day' ) ) . ' 00:00:00' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * UTC bounds for a site-local date range. Columns stored in UTC
	 * (users.user_registered) must be compared against these, not
	 * the local dates: comparing UTC values to local boundaries
	 * hid evening registrations (A-8). Returns [from, to) strings.
	 */
	private static function utc_bounds( $range ) {
		$tz   = wp_timezone();
		$utc  = new DateTimeZone( 'UTC' );
		$from = ( new DateTimeImmutable( $range['from'] . ' 00:00:00', $tz ) )->setTimezone( $utc )->format( 'Y-m-d H:i:s' );
		$to   = ( new DateTimeImmutable( $range['to'] . ' 00:00:00', $tz ) )->modify( '+1 day' )->setTimezone( $utc )->format( 'Y-m-d H:i:s' );
		return array( $from, $to );
	}

	private static function range_where_utc( $column, $range ) {
		global $wpdb;
		list( $from, $to ) = self::utc_bounds( $range );
		return $wpdb->prepare( "{$column} >= %s AND {$column} < %s", $from, $to ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	private static function popular_courses( $range, $limit ) {
		return self::cached( 'popular|' . $range['from'] . '|' . $range['to'] . '|' . self::scope_key() . '|' . $limit, static function () use ( $range, $limit ) {
			global $wpdb;
			$table = SV_DB::table( 'enrollments' );
			$where = self::range_where( 'enrolled_at', $range ) . self::scope_sql( 'course_id' );
			$rows  = $wpdb->get_results( "SELECT course_id, COUNT(*) AS students FROM {$table} WHERE {$where} GROUP BY course_id ORDER BY students DESC LIMIT " . (int) $limit ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$titles = self::course_titles( array_map( static function ( $r ) { return (int) $r->course_id; }, (array) $rows ) );
			$out = array();
			foreach ( (array) $rows as $r ) {
				$out[] = array( 'course_id' => (int) $r->course_id, 'title' => $titles[ (int) $r->course_id ] ?? ( '#' . $r->course_id ), 'students' => (int) $r->students );
			}
			return $out;
		} );
	}

	private static function last_enrolled_courses( $range, $limit ) {
		return self::cached( 'last_enrolled|' . $range['from'] . '|' . $range['to'] . '|' . self::scope_key() . '|' . $limit, static function () use ( $range, $limit ) {
			global $wpdb;
			$table = SV_DB::table( 'enrollments' );
			$where = self::range_where( 'enrolled_at', $range ) . self::scope_sql( 'course_id' );
			$rows  = $wpdb->get_results( "SELECT course_id, MAX(enrolled_at) AS last_at FROM {$table} WHERE {$where} GROUP BY course_id ORDER BY last_at DESC LIMIT " . (int) $limit ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$titles = self::course_titles( array_map( static function ( $r ) { return (int) $r->course_id; }, (array) $rows ) );
			$out = array();
			foreach ( (array) $rows as $r ) {
				$out[] = array( 'course_id' => (int) $r->course_id, 'title' => $titles[ (int) $r->course_id ] ?? ( '#' . $r->course_id ), 'last_at' => $r->last_at );
			}
			return $out;
		} );
	}

	private static function recent_reviews( $range, $limit ) {
		global $wpdb;
		$table = SV_DB::table( 'reviews' );
		$where = self::range_where( 'created_at', $range ) . self::scope_sql( 'course_id' );
		$rows  = $wpdb->get_results( "SELECT * FROM {$table} WHERE {$where} ORDER BY created_at DESC, id DESC LIMIT " . (int) $limit ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$users = self::users_map( array_map( static function ( $r ) { return (int) $r->user_id; }, (array) $rows ) );
		$titles = self::course_titles( array_map( static function ( $r ) { return (int) $r->course_id; }, (array) $rows ) );
		$out = array();
		foreach ( (array) $rows as $r ) {
			$out[] = array(
				'id'           => (int) $r->id,
				'user'         => $users[ (int) $r->user_id ] ?? null,
				'course_title' => $titles[ (int) $r->course_id ] ?? ( '#' . $r->course_id ),
				'rating'       => (int) $r->rating,
				'body'         => (string) $r->body,
				'created_at'   => $r->created_at,
			);
		}
		return $out;
	}

	private static function new_students( $range, $limit ) {
		global $wpdb;
		$table = SV_DB::table( 'enrollments' );
		$where = self::range_where_utc( 'u.user_registered', $range ) . self::scope_sql( 'e.course_id' );
		$ids   = $wpdb->get_col( "SELECT DISTINCT u.ID FROM {$wpdb->users} u JOIN {$table} e ON e.user_id = u.ID WHERE {$where} ORDER BY u.user_registered DESC LIMIT " . (int) $limit ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$users = self::users_map( $ids );
		$out   = array();
		foreach ( (array) $ids as $id ) {
			if ( isset( $users[ (int) $id ] ) ) {
				$out[] = $users[ (int) $id ];
			}
		}
		return $out;
	}

	private static function new_teachers( $range, $limit ) {
		$ids = class_exists( 'SV_Replica_Instructors' ) ? SV_Replica_Instructors::instructor_ids() : array();
		if ( ! $ids ) {
			return array();
		}
		global $wpdb;
		$where = self::range_where_utc( 'user_registered', $range );
		$found = $wpdb->get_col( "SELECT ID FROM {$wpdb->users} WHERE ID IN (" . implode( ',', array_map( 'intval', $ids ) ) . ") AND {$where} ORDER BY user_registered DESC LIMIT " . (int) $limit ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$users = self::users_map( $found );
		$out   = array();
		foreach ( (array) $found as $id ) {
			if ( isset( $users[ (int) $id ] ) ) {
				$out[] = $users[ (int) $id ];
			}
		}
		return $out;
	}

	// ---------------------------------------------------------------------
	// Series + Woo order scan
	// ---------------------------------------------------------------------

	/**
	 * Daily (or weekly for long ranges) series for a metric.
	 * Metrics: earning | enrolled | refund | discount.
	 * Returns list of [label, value] for SV_Replica_Core::line_chart().
	 */
	public static function series( $metric, $range, $course_id = 0 ) {
		$metric = in_array( $metric, array( 'earning', 'enrolled', 'refund', 'discount' ), true ) ? $metric : 'earning';
		return self::cached( 'series|' . $metric . '|' . $range['from'] . '|' . $range['to'] . '|' . self::scope_key() . '|' . (int) $course_id, static function () use ( $metric, $range, $course_id ) {
			$daily = self::daily_values( $metric, $range, $course_id );
			return self::bucket_series( $daily, $range );
		} );
	}

	/** Map of Y-m-d => value for a metric (unbucketed). */
	private static function daily_values( $metric, $range, $course_id ) {
		global $wpdb;
		$from = $range['from'] . ' 00:00:00';
		$to   = gmdate( 'Y-m-d', strtotime( $range['to'] . ' +1 day' ) ) . ' 00:00:00';

		if ( 'enrolled' === $metric ) {
			$table = SV_DB::table( 'enrollments' );
			$where = $wpdb->prepare( 'enrolled_at >= %s AND enrolled_at < %s', $from, $to ) . self::scope_sql( 'course_id' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $course_id ) {
				$where .= $wpdb->prepare( ' AND course_id = %d', (int) $course_id ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
			$rows = $wpdb->get_results( "SELECT DATE(enrolled_at) AS day, COUNT(*) AS total FROM {$table} WHERE {$where} GROUP BY DATE(enrolled_at)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$out  = array();
			foreach ( (array) $rows as $r ) {
				$out[ $r->day ] = (float) $r->total;
			}
			return $out;
		}

		// Instructor money comes from the commission ledger.
		$scope = self::scope_ids();
		if ( null !== $scope && ! $course_id && in_array( $metric, array( 'earning', 'refund' ), true ) ) {
			$table = SV_DB::table( 'earnings' );
			if ( 'earning' === $metric ) {
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT DATE(created_at) AS day, SUM(amount) AS total FROM {$table} WHERE instructor_id = %d AND status IN ('available','pending') AND created_at >= %s AND created_at < %s GROUP BY DATE(created_at)", get_current_user_id(), $from, $to ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			} else {
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT DATE(COALESCE(updated_at, created_at)) AS day, SUM(amount) AS total FROM {$table} WHERE instructor_id = %d AND status = 'reversed' AND COALESCE(updated_at, created_at) >= %s AND COALESCE(updated_at, created_at) < %s GROUP BY DATE(COALESCE(updated_at, created_at))", get_current_user_id(), $from, $to ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
			$out = array();
			foreach ( (array) $rows as $r ) {
				$out[ $r->day ] = (float) $r->total;
			}
			return $out;
		}

		$scan = self::order_scan( $range );
		if ( $course_id ) {
			$key = 'course_daily_' . $metric;
			return $scan[ $key ][ (int) $course_id ] ?? array();
		}
		return $scan[ 'daily_' . $metric ] ?? array();
	}

	/** Fill gaps and bucket weekly when the range spans > 120 days. */
	private static function bucket_series( $daily, $range ) {
		$days   = array();
		$cursor = strtotime( $range['from'] );
		$end    = strtotime( $range['to'] );
		while ( $cursor <= $end ) {
			$day          = gmdate( 'Y-m-d', $cursor );
			$days[ $day ] = (float) ( $daily[ $day ] ?? 0 );
			$cursor       = strtotime( '+1 day', $cursor );
		}
		$series = array();
		if ( count( $days ) > 120 ) {
			$weeks = array();
			foreach ( $days as $day => $value ) {
				$monday = gmdate( 'Y-m-d', strtotime( $day . ' -' . ( (int) gmdate( 'N', strtotime( $day ) ) - 1 ) . ' days' ) );
				$weeks[ $monday ] = ( $weeks[ $monday ] ?? 0 ) + $value;
			}
			foreach ( $weeks as $monday => $value ) {
				$series[] = array( wp_date( 'M j', ( new DateTimeImmutable( $monday . ' 12:00:00', wp_timezone() ) )->getTimestamp() ), round( $value, 2 ) );
			}
			return $series;
		}
		foreach ( $days as $day => $value ) {
			$series[] = array( wp_date( 'M j', ( new DateTimeImmutable( $day . ' 12:00:00', wp_timezone() ) )->getTimestamp() ), round( $value, 2 ) );
		}
		return $series;
	}

	/**
	 * Cached Woo scan for a range+scope: daily earning/refund/discount,
	 * per-course daily maps, per-course revenue, plan revenue, LMS order
	 * rows for the Sales tab, and totals.
	 */
	public static function order_scan( $range ) {
		return self::cached( 'scan|' . $range['from'] . '|' . $range['to'] . '|' . self::scope_key(), static function () use ( $range ) {
			$out = array(
				'daily_earning'         => array(),
				'daily_refund'          => array(),
				'daily_discount'        => array(),
				'course_daily_earning'  => array(),
				'course_daily_refund'   => array(),
				'course_daily_discount' => array(),
				'course_revenue'        => array(),
				'plan_revenue'          => array(),
				'plan_order_amounts'    => array(),
				'orders'                => array(),
				'totals'                => array( 'sales' => 0, 'revenue' => 0.0, 'revenue_gross' => 0.0, 'refunds' => 0.0, 'refund_count' => 0, 'discounts' => 0.0, 'legacy_sales' => 0, 'legacy_revenue' => 0.0, 'legacy_refunds' => 0.0, 'legacy_net' => 0.0, 'unmapped_revenue' => 0.0, 'unmapped_refunds' => 0.0, 'other_charges' => 0.0 ),
			);
			if ( ! function_exists( 'wc_get_orders' ) ) {
				return $out;
			}
			$scope = self::scope_ids();
			$date_arg = $range['from'] . '...' . $range['to'];

			// Migrated Tutor records are not cash revenue (A-6).
			$is_legacy = static function ( $order ) {
				return 'sv-tutor-import' === $order->get_created_via() || 'tutor-legacy' === $order->get_payment_method();
			};

			$bundle_courses = static function ( $bundle_id ) {
				return class_exists( 'SV_P2_Commerce' ) ? SV_P2_Commerce::bundle_courses( $bundle_id ) : array_map( 'absint', (array) get_post_meta( $bundle_id, '_sv_bundle_course_ids', true ) );
			};
			$item_lms = static function ( $item ) use ( $bundle_courses ) {
				$pid = $item->get_product_id();
				$vid = $item->get_variation_id();
				$cid = SV_Enrollment::course_for_product( $pid );
				if ( ! $cid && $vid ) {
					$cid = SV_Enrollment::course_for_product( $vid );
				}
				$bid  = (int) get_post_meta( $pid, '_sv_bundle_id', true );
				$plan = (int) get_post_meta( $pid, '_sv_plan_id', true );
				if ( ! $bid && $vid ) {
					$bid = (int) get_post_meta( $vid, '_sv_bundle_id', true );
				}
				if ( ! $plan && $vid ) {
					$plan = (int) get_post_meta( $vid, '_sv_plan_id', true );
				}
				return array( 'course_id' => $cid, 'bundle_id' => $bid, 'plan_id' => $plan, 'bundle_courses' => $bid ? $bundle_courses( $bid ) : array() );
			};
			$in_scope = static function ( $lms ) use ( $scope ) {
				if ( null === $scope ) {
					return true;
				}
				if ( $lms['course_id'] ) {
					return in_array( (int) $lms['course_id'], $scope, true );
				}
				if ( $lms['bundle_id'] ) {
					return (bool) array_intersect( $lms['bundle_courses'], $scope );
				}
				// Plan items: instructors earn via the ledger, not plan sales.
				return false;
			};

			$orders = wc_get_orders( array(
				'type'         => 'shop_order',
				'status'       => array( 'completed', 'processing', 'refunded' ),
				'date_created' => $date_arg,
				'limit'        => -1,
				'orderby'      => 'date',
				'order'        => 'DESC',
				'return'       => 'objects',
			) );
			foreach ( (array) $orders as $order ) {
				// J1-8 (QA 2026-12-18): HPOS returns OrderRefund objects
				// that lack order methods (get_customer_id fatals). Only
				// real shop orders enter the revenue scan.
				if ( ! $order instanceof WC_Order || 'shop_order' !== $order->get_type() || ! method_exists( $order, 'get_customer_id' ) ) {
					continue;
				}
				$day          = $order->get_date_created() ? $order->get_date_created()->date( 'Y-m-d' ) : $range['from'];
				$order_total  = (float) $order->get_total();
				$customer_id  = (int) $order->get_customer_id();
				$customer     = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ) ?: $order->get_billing_email();
				$order_date   = $order->get_date_created() ? $order->get_date_created()->date( 'Y-m-d H:i:s' ) : '';

				if ( $is_legacy( $order ) ) {
					if ( null !== $scope ) {
						continue; // Migrated records never enter instructor scope.
					}
					$titles = array();
					foreach ( $order->get_items() as $item ) {
						$titles[] = $item->get_name();
					}
					$out['totals']['legacy_revenue'] += $order_total;
					if ( 'refunded' !== $order->get_status() ) {
						$out['totals']['legacy_sales']++;
					}
					$out['orders'][] = array(
						'id'            => (int) $order->get_id(),
						'date'          => $order_date,
						'customer_id'   => $customer_id,
						'customer_name' => $customer,
						'courses'       => array_values( array_unique( array_filter( $titles ) ) ),
						'amount'        => round( $order_total, 2 ),
						'discount'      => (float) $order->get_discount_total(),
						'status'        => $order->get_status(),
						'legacy'        => true,
					);
					continue;
				}

				$scoped_sum    = 0.0;
				$item_sum      = 0.0;
				$unmapped_sum  = 0.0;
				$titles        = array();
				$course_totals = array();
				foreach ( $order->get_items() as $item ) {
					$lms   = $item_lms( $item );
					$total = (float) $item->get_total();
					$item_sum += $total;
					if ( ! $lms['course_id'] && ! $lms['bundle_id'] && ! $lms['plan_id'] ) {
						$unmapped_sum += $total;
						$titles[] = $item->get_name();
						continue;
					}
					if ( $lms['plan_id'] ) {
						$out['plan_revenue'][ $lms['plan_id'] ] = ( $out['plan_revenue'][ $lms['plan_id'] ] ?? 0 ) + $total;
						$out['plan_order_amounts'][ $order->get_id() ] = ( $out['plan_order_amounts'][ $order->get_id() ] ?? 0 ) + $total;
						$titles[] = get_the_title( $lms['plan_id'] ) ?: $item->get_name();
					}
					if ( $lms['course_id'] ) {
						$course_totals[ $lms['course_id'] ] = ( $course_totals[ $lms['course_id'] ] ?? 0 ) + $total;
						$titles[] = get_the_title( $lms['course_id'] ) ?: $item->get_name();
					}
					if ( $lms['bundle_id'] ) {
						$titles[] = get_the_title( $lms['bundle_id'] ) ?: $item->get_name();
					}
					if ( $in_scope( $lms ) ) {
						$scoped_sum += $total;
					}
				}
				// Admin headline uses the WooCommerce order total so it
				// reconciles exactly; instructor scope keeps their items.
				$gross = null === $scope ? $order_total : $scoped_sum;
				if ( $gross <= 0 && null !== $scope ) {
					continue;
				}
				if ( null === $scope && $item_sum <= 0 && $order_total <= 0 ) {
					continue;
				}
				$discount = (float) $order->get_discount_total();
				$out['daily_earning'][ $day ]  = ( $out['daily_earning'][ $day ] ?? 0 ) + $gross;
				$out['daily_discount'][ $day ] = ( $out['daily_discount'][ $day ] ?? 0 ) + $discount;
				if ( 'refunded' !== $order->get_status() ) {
					$out['totals']['sales']++;
				}
				$out['totals']['revenue_gross'] += $gross;
				$out['totals']['discounts']     += $discount;
				if ( null === $scope ) {
					$out['totals']['unmapped_revenue'] += $unmapped_sum;
					$out['totals']['other_charges']    += $order_total - $item_sum;
				}
				foreach ( $course_totals as $cid => $total ) {
					if ( null !== $scope && ! in_array( (int) $cid, $scope, true ) ) {
						continue;
					}
					$out['course_revenue'][ $cid ] = ( $out['course_revenue'][ $cid ] ?? 0 ) + $total;
					$out['course_daily_earning'][ $cid ][ $day ] = ( $out['course_daily_earning'][ $cid ][ $day ] ?? 0 ) + $total;
					if ( $discount > 0 && $scoped_sum > 0 ) {
						$share = round( $discount * ( $total / $scoped_sum ), 2 );
						$out['course_daily_discount'][ $cid ][ $day ] = ( $out['course_daily_discount'][ $cid ][ $day ] ?? 0 ) + $share;
					}
				}
				$out['orders'][] = array(
					'id'            => (int) $order->get_id(),
					'date'          => $order_date,
					'customer_id'   => $customer_id,
					'customer_name' => $customer,
					'courses'       => array_values( array_unique( array_filter( $titles ) ) ),
					'amount'        => round( $gross, 2 ),
					'discount'      => $discount,
					'status'        => $order->get_status(),
					'legacy'        => false,
				);
			}

			// Refunds (full + partial) from Woo refund objects, netted
			// against revenue (A-7). Shares follow parent line-item totals.
			$refunds = wc_get_orders( array(
				'type'         => 'shop_order_refund',
				'date_created' => $date_arg,
				'limit'        => -1,
				'return'       => 'objects',
			) );
			foreach ( (array) $refunds as $refund ) {
				$parent_id = (int) $refund->get_parent_id();
				$parent    = $parent_id ? wc_get_order( $parent_id ) : null;
				if ( ! $parent ) {
					continue;
				}
				$amount = abs( (float) $refund->get_total() );
				$day    = $refund->get_date_created() ? $refund->get_date_created()->date( 'Y-m-d' ) : $range['from'];
				if ( $is_legacy( $parent ) ) {
					if ( null === $scope ) {
						$out['totals']['legacy_refunds'] += $amount;
					}
					continue;
				}
				$item_sum      = 0.0;
				$course_totals = array();
				$plan_totals   = array();
				$unmapped_sum  = 0.0;
				foreach ( $parent->get_items() as $item ) {
					$lms   = $item_lms( $item );
					$total = (float) $item->get_total();
					$item_sum += $total;
					if ( $lms['course_id'] ) {
						$course_totals[ $lms['course_id'] ] = ( $course_totals[ $lms['course_id'] ] ?? 0 ) + $total;
					} elseif ( $lms['plan_id'] ) {
						$plan_totals[ $lms['plan_id'] ] = ( $plan_totals[ $lms['plan_id'] ] ?? 0 ) + $total;
					} elseif ( ! $lms['bundle_id'] ) {
						$unmapped_sum += $total;
					}
				}
				$scoped_refund = 0.0;
				foreach ( $course_totals as $cid => $total ) {
					if ( null !== $scope && ! in_array( (int) $cid, $scope, true ) ) {
						continue;
					}
					$share = $item_sum > 0 ? $amount * ( $total / $item_sum ) : $amount / max( 1, count( $course_totals ) );
					$scoped_refund += $share;
					$out['course_revenue'][ $cid ] = ( $out['course_revenue'][ $cid ] ?? 0 ) - $share;
					$out['course_daily_refund'][ $cid ][ $day ] = ( $out['course_daily_refund'][ $cid ][ $day ] ?? 0 ) + $share;
				}
				foreach ( $plan_totals as $pid => $total ) {
					if ( null !== $scope ) {
						continue;
					}
					$share = $item_sum > 0 ? $amount * ( $total / $item_sum ) : 0.0;
					$scoped_refund += $share;
					$out['plan_revenue'][ $pid ] = ( $out['plan_revenue'][ $pid ] ?? 0 ) - $share;
				}
				if ( null === $scope ) {
					$unmapped_share = $item_sum > 0 ? $amount * ( $unmapped_sum / $item_sum ) : ( $course_totals || $plan_totals ? 0.0 : $amount );
					$out['totals']['unmapped_refunds'] += $unmapped_share;
					$scoped_refund += $unmapped_share;
					// Any remainder (tax/shipping/fees refunded) still nets.
					$scoped_refund = $amount;
				}
				if ( $scoped_refund <= 0 ) {
					continue;
				}
				$out['daily_refund'][ $day ] = ( $out['daily_refund'][ $day ] ?? 0 ) + $scoped_refund;
				$out['totals']['refunds'] += $scoped_refund;
				$out['totals']['refund_count']++;
			}

			// Net the daily series: earning on a day is gross minus
			// refunds issued that day, matching the headline.
			foreach ( $out['daily_refund'] as $day => $amount ) {
				$out['daily_earning'][ $day ] = ( $out['daily_earning'][ $day ] ?? 0 ) - $amount;
			}
			foreach ( $out['course_daily_refund'] as $cid => $days ) {
				foreach ( $days as $day => $amount ) {
					$out['course_daily_earning'][ $cid ][ $day ] = ( $out['course_daily_earning'][ $cid ][ $day ] ?? 0 ) - $amount;
				}
			}
			$out['totals']['revenue']    = $out['totals']['revenue_gross'] - $out['totals']['refunds'];
			$out['totals']['legacy_net'] = $out['totals']['legacy_revenue'] - $out['totals']['legacy_refunds'];
			return $out;
		} );
	}

	// ---------------------------------------------------------------------
	// Subscriptions tab
	// ---------------------------------------------------------------------

	private static function tab_subscriptions( $range ) {
		global $wpdb;
		self::range_picker( $range, array( 'tab' => 'subscriptions' ) );
		$table = SV_DB::table( 'subscriptions' );
		$now   = current_time( 'mysql' );
		$stats = self::cached( 'sub_stats|' . $range['from'] . '|' . $range['to'] . '|' . self::scope_key(), static function () use ( $table, $range, $now ) {
			global $wpdb;
			$scope = self::scope_ids();
			$rows  = $wpdb->get_results( "SELECT * FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$out   = array( 'total' => 0, 'active' => 0, 'expired' => 0, 'cancelled' => 0, 'revenue' => 0.0 );
			$scan  = self::order_scan( $range );
			foreach ( (array) $rows as $row ) {
				if ( null !== $scope ) {
					$plan_courses = class_exists( 'SV_P2_Subscriptions' ) ? SV_P2_Subscriptions::plan_granted_course_ids( (int) $row->plan_id ) : array();
					if ( ! array_intersect( $plan_courses, $scope ) ) {
						continue;
					}
				}
				$out['total']++;
				if ( 'cancelled' === $row->status ) {
					$out['cancelled']++;
				} elseif ( 'active' === $row->status && strtotime( $row->expires_at ) > strtotime( $now ) ) {
					$out['active']++;
				} else {
					$out['expired']++;
				}
			}
			foreach ( $scan['plan_revenue'] as $plan_id => $amount ) {
				if ( null !== $scope ) {
					$plan_courses = class_exists( 'SV_P2_Subscriptions' ) ? SV_P2_Subscriptions::plan_granted_course_ids( (int) $plan_id ) : array();
					if ( ! array_intersect( $plan_courses, $scope ) ) {
						continue;
					}
				}
				$out['revenue'] += $amount;
			}
			return $out;
		} );

		echo '<div class="sv-rp__stats">';
		$cards = array(
			__( 'Total', 'skillzversity-lms' )         => number_format_i18n( $stats['total'] ),
			__( 'Active', 'skillzversity-lms' )        => number_format_i18n( $stats['active'] ),
			__( 'Expired', 'skillzversity-lms' )       => number_format_i18n( $stats['expired'] ),
			__( 'Cancelled', 'skillzversity-lms' )     => number_format_i18n( $stats['cancelled'] ),
			__( 'Total Revenue', 'skillzversity-lms' ) => SV_Replica_Core::money( $stats['revenue'] ),
		);
		foreach ( $cards as $label => $value ) {
			echo '<div class="sv-rp__stat"><div class="sv-rp__stat-label">' . esc_html( $label ) . '</div><div class="sv-rp__stat-value">' . esc_html( $value ) . '</div></div>';
		}
		echo '</div>';

		$paged  = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$search = isset( $_GET['search'] ) ? sanitize_text_field( wp_unslash( $_GET['search'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$where  = self::range_where( 's.created_at', $range );
		$like   = '';
		if ( '' !== $search ) {
			$like = $wpdb->prepare( ' AND (u.display_name LIKE %s OR u.user_email LIKE %s)', '%' . $wpdb->esc_like( $search ) . '%', '%' . $wpdb->esc_like( $search ) . '%' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		$rows  = $wpdb->get_results( "SELECT s.* FROM {$table} s JOIN {$wpdb->users} u ON u.ID = s.user_id WHERE {$where}{$like} ORDER BY s.created_at DESC" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$scope = self::scope_ids();
		if ( null !== $scope ) {
			$rows = array_values( array_filter( (array) $rows, static function ( $row ) use ( $scope ) {
				$plan_courses = class_exists( 'SV_P2_Subscriptions' ) ? SV_P2_Subscriptions::plan_granted_course_ids( (int) $row->plan_id ) : array();
				return (bool) array_intersect( $plan_courses, $scope );
			} ) );
		}
		$total = count( $rows );
		$rows  = array_slice( $rows, ( $paged - 1 ) * self::PER_PAGE, self::PER_PAGE );
		$users = self::users_map( array_map( static function ( $r ) { return (int) $r->user_id; }, $rows ) );
		$scan  = self::order_scan( $range );

		echo '<form method="get">';
		echo '<input type="hidden" name="page" value="sv-reports"><input type="hidden" name="tab" value="subscriptions">';
		foreach ( self::range_query_args( $range ) as $k => $v ) {
			echo '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
		}
		SV_Replica_Core::toolbar( array( 'search' => $search, 'search_placeholder' => __( 'Search student…', 'skillzversity-lms' ) ) );
		echo '</form>';

		if ( ! $rows ) {
			SV_Replica_Core::empty_state();
			return;
		}
		SV_Replica_Core::table_open( array(
			'student' => array( __( 'Student', 'skillzversity-lms' ), false ),
			'plan'    => array( __( 'Plan', 'skillzversity-lms' ), false ),
			'start'   => array( __( 'Start Date', 'skillzversity-lms' ), false ),
			'end'     => array( __( 'End Date', 'skillzversity-lms' ), false ),
			'status'  => array( __( 'Status', 'skillzversity-lms' ), false ),
			'amount'  => array( __( 'Amount', 'skillzversity-lms' ), false ),
		), '', 'desc', false );
		foreach ( $rows as $row ) {
			$user   = $users[ (int) $row->user_id ] ?? null;
			$status = 'cancelled' === $row->status ? 'cancelled' : ( 'active' === $row->status && strtotime( $row->expires_at ) > strtotime( $now ) ? 'active' : 'expired' );
			$amount = $scan['plan_order_amounts'][ (int) $row->order_id ] ?? ( class_exists( 'SV_P2_Subscriptions' ) ? SV_P2_Subscriptions::plan_price( (int) $row->plan_id ) : 0 );
			echo '<tr>';
			echo '<td><span class="sv-rp__person">' . SV_Replica_Core::avatar( $user, 28 ) . '<span class="sv-rp__person-name">' . esc_html( $user ? $user->display_name : '—' ) . '</span></span></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<td>' . esc_html( get_the_title( (int) $row->plan_id ) ?: ( '#' . $row->plan_id ) ) . '</td>';
			echo '<td>' . esc_html( SV_Replica_Core::date_fmt( $row->starts_at ) ) . '</td>';
			echo '<td>' . esc_html( SV_Replica_Core::date_fmt( $row->expires_at ) ) . '</td>';
			echo '<td>' . SV_Replica_Core::status_badge( $status ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<td>' . esc_html( SV_Replica_Core::money( $amount ) ) . '</td>';
			echo '</tr>';
		}
		SV_Replica_Core::table_close();
		SV_Replica_Core::pagination( $total, self::PER_PAGE, $paged );
	}

	// ---------------------------------------------------------------------
	// Courses tab + detail
	// ---------------------------------------------------------------------

	private static function tab_courses( $range ) {
		self::range_picker( $range, array( 'tab' => 'courses' ) );
		$search  = isset( $_GET['search'] ) ? sanitize_text_field( wp_unslash( $_GET['search'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$orderby = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'students'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$order   = isset( $_GET['order'] ) && 'asc' === sanitize_key( wp_unslash( $_GET['order'] ) ) ? 'asc' : 'desc'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$paged   = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		$courses = self::scoped_courses();
		if ( '' !== $search ) {
			$courses = array_values( array_filter( $courses, static function ( $c ) use ( $search ) {
				return false !== stripos( $c->post_title, $search );
			} ) );
		}
		$ids = array_map( static function ( $c ) { return (int) $c->ID; }, $courses );

		global $wpdb;
		$students = array();
		if ( $ids ) {
			$table = SV_DB::table( 'enrollments' );
			$where = self::range_where( 'enrolled_at', $range );
			$rows  = $wpdb->get_results( "SELECT course_id, COUNT(*) AS cnt FROM {$table} WHERE {$where} AND course_id IN (" . implode( ',', $ids ) . ') GROUP BY course_id' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			foreach ( (array) $rows as $r ) {
				$students[ (int) $r->course_id ] = (int) $r->cnt;
			}
		}
		$scan    = self::order_scan( $range );
		$ratings = self::rating_map( $ids );

		$rows = array();
		foreach ( $courses as $course ) {
			$cid = (int) $course->ID;
			$rows[] = array(
				'id'       => $cid,
				'title'    => $course->post_title,
				'status'   => $course->post_status,
				'students' => $students[ $cid ] ?? 0,
				'revenue'  => (float) ( $scan['course_revenue'][ $cid ] ?? 0 ),
				'rating'   => $ratings[ $cid ]['avg'] ?? 0,
				'reviews'  => $ratings[ $cid ]['count'] ?? 0,
			);
		}
		$sort_key = in_array( $orderby, array( 'title', 'students', 'revenue', 'rating' ), true ) ? $orderby : 'students';
		usort( $rows, static function ( $a, $b ) use ( $sort_key, $order ) {
			$cmp = 'title' === $sort_key ? strcasecmp( $a['title'], $b['title'] ) : ( $a[ $sort_key ] <=> $b[ $sort_key ] );
			return 'asc' === $order ? $cmp : -$cmp;
		} );
		$total = count( $rows );
		$rows  = array_slice( $rows, ( $paged - 1 ) * self::PER_PAGE, self::PER_PAGE );

		echo '<form method="get">';
		echo '<input type="hidden" name="page" value="sv-reports"><input type="hidden" name="tab" value="courses">';
		foreach ( self::range_query_args( $range ) as $k => $v ) {
			echo '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
		}
		SV_Replica_Core::toolbar( array( 'search' => $search, 'search_placeholder' => __( 'Search courses…', 'skillzversity-lms' ) ) );
		echo '</form>';

		if ( ! $rows ) {
			SV_Replica_Core::empty_state( '' !== $search ? __( 'No Courses Found. Try using different keywords.', 'skillzversity-lms' ) : '' );
			return;
		}
		SV_Replica_Core::table_open( array(
			'title'    => array( __( 'Course', 'skillzversity-lms' ), true ),
			'students' => array( __( 'Students', 'skillzversity-lms' ), true ),
			'revenue'  => array( __( 'Revenue', 'skillzversity-lms' ), true ),
			'rating'   => array( __( 'Rating', 'skillzversity-lms' ), true ),
			'action'   => array( __( 'Action', 'skillzversity-lms' ), false ),
		), $sort_key, $order, false );
		foreach ( $rows as $row ) {
			$detail = self::page_url( array_merge( array( 'tab' => 'courses', 'course_id' => $row['id'] ), self::range_query_args( $range ) ) );
			echo '<tr>';
			echo '<td><span class="sv-rp__person">' . ( has_post_thumbnail( $row['id'] ) ? '<img class="sv-rp__thumb" src="' . esc_url( get_the_post_thumbnail_url( $row['id'], 'thumbnail' ) ) . '" alt="">' : '' ) . '<span class="sv-rp__person-name"><a href="' . esc_url( $detail ) . '">' . esc_html( $row['title'] ) . '</a></span></span></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<td>' . esc_html( number_format_i18n( $row['students'] ) ) . '</td>';
			echo '<td>' . esc_html( SV_Replica_Core::money( $row['revenue'] ) ) . '</td>';
			echo '<td>' . self::stars( $row['rating'] ) . ' <span class="sv-rp__muted">' . esc_html( $row['reviews'] ? number_format_i18n( $row['rating'], 1 ) . ' (' . number_format_i18n( $row['reviews'] ) . ')' : __( 'No reviews', 'skillzversity-lms' ) ) . '</span></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<td><a class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" href="' . esc_url( $detail ) . '">' . esc_html__( 'Details', 'skillzversity-lms' ) . '</a></td>';
			echo '</tr>';
		}
		SV_Replica_Core::table_close();
		SV_Replica_Core::pagination( $total, self::PER_PAGE, $paged );
	}

	private static function course_detail( $course_id, $range ) {
		$course = get_post( $course_id );
		if ( ! $course || 'sv_course' !== $course->post_type || ! SV_Replica_Core::can_manage_course( $course_id ) ) {
			SV_Replica_Core::empty_state( __( 'Course not found.', 'skillzversity-lms' ) );
			return;
		}
		echo '<a class="sv-rp__back" href="' . esc_url( self::page_url( array_merge( array( 'tab' => 'courses' ), self::range_query_args( $range ) ) ) ) . '">← ' . esc_html__( 'Back to Courses', 'skillzversity-lms' ) . '</a>';
		self::range_picker( $range, array( 'tab' => 'courses', 'course_id' => $course_id ) );

		global $wpdb;
		$enrollments = SV_DB::table( 'enrollments' );
		$reviews_t   = SV_DB::table( 'reviews' );
		$enrolled    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$enrollments} WHERE course_id = %d", $course_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$completed   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$enrollments} WHERE course_id = %d AND status = 'completed'", $course_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$review_cnt  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$reviews_t} WHERE course_id = %d", $course_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$scan        = self::order_scan( $range );
		$revenue     = (float) ( $scan['course_revenue'][ $course_id ] ?? 0 );
		$rating      = self::rating_map( array( $course_id ) )[ $course_id ] ?? array( 'avg' => 0, 'count' => 0 );

		echo '<div class="sv-rp__card svr-course-head">';
		if ( has_post_thumbnail( $course_id ) ) {
			echo '<img class="svr-course-thumb" src="' . esc_url( get_the_post_thumbnail_url( $course_id, 'medium' ) ) . '" alt="">';
		}
		echo '<div><h2 class="svr-course-title">' . esc_html( $course->post_title ) . '</h2>';
		echo '<p>' . self::stars( $rating['avg'] ) . ' <span class="sv-rp__muted">' . esc_html( $rating['count'] ? number_format_i18n( $rating['avg'], 1 ) . ' · ' . sprintf( __( '%s reviews', 'skillzversity-lms' ), number_format_i18n( $rating['count'] ) ) : __( 'No reviews yet', 'skillzversity-lms' ) ) . '</span></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<p><a class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" href="' . esc_url( get_permalink( $course_id ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'View Course', 'skillzversity-lms' ) . '</a></p></div></div>';

		echo '<div class="sv-rp__stats">';
		$cards = array(
			__( 'Enrolled', 'skillzversity-lms' )  => number_format_i18n( $enrolled ),
			__( 'Completed', 'skillzversity-lms' ) => number_format_i18n( $completed ),
			__( 'Revenue', 'skillzversity-lms' )   => SV_Replica_Core::money( $revenue ),
			__( 'Reviews', 'skillzversity-lms' )   => number_format_i18n( $review_cnt ),
		);
		foreach ( $cards as $label => $value ) {
			echo '<div class="sv-rp__stat"><div class="sv-rp__stat-label">' . esc_html( $label ) . '</div><div class="sv-rp__stat-value">' . esc_html( $value ) . '</div></div>';
		}
		echo '</div>';

		SV_Replica_Core::card_open( __( 'Earnings & enrollments', 'skillzversity-lms' ) );
		self::chart_card( $range, array(
			'earning'  => __( 'Total Earning', 'skillzversity-lms' ),
			'enrolled' => __( 'Course Enrolled', 'skillzversity-lms' ),
		), 'earning', $course_id );
		SV_Replica_Core::card_close();

		// Students table.
		$paged = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$offset = ( $paged - 1 ) * self::PER_PAGE;
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$enrollments} WHERE course_id = %d ORDER BY enrolled_at DESC LIMIT %d OFFSET %d", $course_id, self::PER_PAGE, $offset ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$users = self::users_map( array_map( static function ( $r ) { return (int) $r->user_id; }, (array) $rows ) );
		$item_ids = SV_CPT::course_item_ids( $course_id );
		$done_map = array();
		if ( $rows && $item_ids ) {
			$progress = SV_DB::table( 'progress' );
			$uids     = implode( ',', array_map( static function ( $r ) { return (int) $r->user_id; }, (array) $rows ) );
			$done_rows = $wpdb->get_results( "SELECT user_id, COUNT(*) AS done FROM {$progress} WHERE course_id = " . (int) $course_id . " AND status = 'completed' AND user_id IN ({$uids}) AND item_id IN (" . implode( ',', array_map( 'intval', $item_ids ) ) . ') GROUP BY user_id' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			foreach ( (array) $done_rows as $r ) {
				$done_map[ (int) $r->user_id ] = (int) $r->done;
			}
		}
		SV_Replica_Core::card_open( __( 'Students', 'skillzversity-lms' ) );
		if ( ! $rows ) {
			SV_Replica_Core::empty_state();
		} else {
			SV_Replica_Core::table_open( array(
				'student'  => array( __( 'Student', 'skillzversity-lms' ), false ),
				'date'     => array( __( 'Enroll Date', 'skillzversity-lms' ), false ),
				'progress' => array( __( 'Progress', 'skillzversity-lms' ), false ),
				'status'   => array( __( 'Status', 'skillzversity-lms' ), false ),
			), '', 'desc', false );
			$total_items = count( $item_ids );
			foreach ( $rows as $row ) {
				$user    = $users[ (int) $row->user_id ] ?? null;
				$percent = $total_items ? (int) round( ( $done_map[ (int) $row->user_id ] ?? 0 ) * 100 / $total_items ) : 0;
				$status  = 'completed' === $row->status ? array( __( 'Completed', 'skillzversity-lms' ), 'green' ) : ( 'active' === $row->status ? array( __( 'In Progress', 'skillzversity-lms' ), 'blue' ) : array( ucfirst( $row->status ), 'grey' ) );
				$detail  = self::page_url( array_merge( array( 'tab' => 'students', 'student_id' => (int) $row->user_id ), self::range_query_args( $range ) ) );
				echo '<tr>';
				echo '<td><span class="sv-rp__person">' . SV_Replica_Core::avatar( $user, 28 ) . '<span class="sv-rp__person-name"><a href="' . esc_url( $detail ) . '">' . esc_html( $user ? $user->display_name : '—' ) . '</a></span></span></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo '<td>' . esc_html( SV_Replica_Core::date_fmt( $row->enrolled_at ) ) . '</td>';
				echo '<td><span class="svr-progress-cell"><span class="sv-rp__progress"><span class="sv-rp__progress-bar" style="width:' . (int) $percent . '%"></span></span> ' . esc_html( $percent . '%' ) . '</span></td>';
				echo '<td>' . SV_Replica_Core::badge( $status[0], $status[1] ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo '</tr>';
			}
			SV_Replica_Core::table_close();
			SV_Replica_Core::pagination( $enrolled, self::PER_PAGE, $paged );
		}
		SV_Replica_Core::card_close();

		// Reviews list.
		SV_Replica_Core::card_open( __( 'Reviews', 'skillzversity-lms' ) );
		$review_rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$reviews_t} WHERE course_id = %d ORDER BY created_at DESC LIMIT 20", $course_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $review_rows ) {
			SV_Replica_Core::empty_state( __( 'No reviews for this course yet.', 'skillzversity-lms' ) );
		} else {
			$review_users = self::users_map( array_map( static function ( $r ) { return (int) $r->user_id; }, $review_rows ) );
			foreach ( $review_rows as $r ) {
				$user = $review_users[ (int) $r->user_id ] ?? null;
				echo '<div class="svr-review-item">';
				echo '<span class="sv-rp__person">' . SV_Replica_Core::avatar( $user, 28 ) . '<span class="sv-rp__person-name">' . esc_html( $user ? $user->display_name : '—' ) . '</span></span> '; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo self::stars( (int) $r->rating ) . ' '; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo SV_Replica_Core::status_badge( 'approved' === $r->status ? 'published' : 'pending' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo '<p class="svr-review-body">' . esc_html( (string) $r->body ) . '</p>';
				echo '<p class="sv-rp__muted">' . esc_html( SV_Replica_Core::date_fmt( $r->created_at ) ) . '</p>';
				echo '</div>';
			}
		}
		SV_Replica_Core::card_close();
	}

	// ---------------------------------------------------------------------
	// Reviews tab
	// ---------------------------------------------------------------------

	private static function tab_reviews( $range ) {
		self::range_picker( $range, array( 'tab' => 'reviews' ) );
		global $wpdb;
		$search        = isset( $_GET['search'] ) ? sanitize_text_field( wp_unslash( $_GET['search'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$course_filter = isset( $_GET['course_filter'] ) ? absint( wp_unslash( $_GET['course_filter'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$rating_filter = isset( $_GET['rating_filter'] ) ? absint( wp_unslash( $_GET['rating_filter'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$status_filter = isset( $_GET['status_filter'] ) ? sanitize_key( wp_unslash( $_GET['status_filter'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$paged         = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		$table = SV_DB::table( 'reviews' );
		$where = self::range_where( 'r.created_at', $range ) . self::scope_sql( 'r.course_id' );
		if ( $course_filter ) {
			$where .= $wpdb->prepare( ' AND r.course_id = %d', $course_filter ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		if ( $rating_filter >= 1 && $rating_filter <= 5 ) {
			$where .= $wpdb->prepare( ' AND r.rating = %d', $rating_filter ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		if ( 'published' === $status_filter ) {
			$where .= " AND r.status = 'approved'";
		} elseif ( 'unpublished' === $status_filter ) {
			$where .= " AND r.status != 'approved'";
		}
		if ( '' !== $search ) {
			$where .= $wpdb->prepare( ' AND (u.display_name LIKE %s OR u.user_email LIKE %s OR r.body LIKE %s)', '%' . $wpdb->esc_like( $search ) . '%', '%' . $wpdb->esc_like( $search ) . '%', '%' . $wpdb->esc_like( $search ) . '%' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} r JOIN {$wpdb->users} u ON u.ID = r.user_id WHERE {$where}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows  = $wpdb->get_results( "SELECT r.* FROM {$table} r JOIN {$wpdb->users} u ON u.ID = r.user_id WHERE {$where} ORDER BY r.created_at DESC, r.id DESC LIMIT " . self::PER_PAGE . ' OFFSET ' . ( ( $paged - 1 ) * self::PER_PAGE ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$users  = self::users_map( array_map( static function ( $r ) { return (int) $r->user_id; }, (array) $rows ) );
		$titles = self::course_titles( array_map( static function ( $r ) { return (int) $r->course_id; }, (array) $rows ) );

		$course_options = array( '0' => __( 'All Courses', 'skillzversity-lms' ) );
		foreach ( self::scoped_courses() as $c ) {
			$course_options[ (string) $c->ID ] = $c->post_title;
		}
		$rating_options = array( '0' => __( 'All Ratings', 'skillzversity-lms' ), '5' => '5 ★', '4' => '4 ★', '3' => '3 ★', '2' => '2 ★', '1' => '1 ★' );
		$status_options = array( '' => __( 'All Statuses', 'skillzversity-lms' ), 'published' => __( 'Published', 'skillzversity-lms' ), 'unpublished' => __( 'Unpublished', 'skillzversity-lms' ) );

		ob_start();
		SV_Replica_Core::counted_select( 'course_filter', (string) $course_filter, $course_options, __( 'Course', 'skillzversity-lms' ) );
		SV_Replica_Core::counted_select( 'rating_filter', (string) $rating_filter, $rating_options, __( 'Rating', 'skillzversity-lms' ) );
		SV_Replica_Core::counted_select( 'status_filter', $status_filter, $status_options, __( 'Status', 'skillzversity-lms' ) );
		$filters_html = ob_get_clean();

		echo '<form method="get">';
		echo '<input type="hidden" name="page" value="sv-reports"><input type="hidden" name="tab" value="reviews">';
		foreach ( self::range_query_args( $range ) as $k => $v ) {
			echo '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
		}
		SV_Replica_Core::toolbar( array(
			'search'             => $search,
			'search_placeholder' => __( 'Search reviews…', 'skillzversity-lms' ),
			'filters_html'       => $filters_html,
			'has_filters'        => $course_filter || $rating_filter || '' !== $status_filter,
		) );
		echo '</form>';

		if ( ! $rows ) {
			SV_Replica_Core::empty_state();
			return;
		}
		SV_Replica_Core::table_open( array(
			'student' => array( __( 'Student', 'skillzversity-lms' ), false ),
			'course'  => array( __( 'Course', 'skillzversity-lms' ), false ),
			'rating'  => array( __( 'Rating', 'skillzversity-lms' ), false ),
			'review'  => array( __( 'Review', 'skillzversity-lms' ), false ),
			'date'    => array( __( 'Date', 'skillzversity-lms' ), false ),
			'status'  => array( __( 'Status', 'skillzversity-lms' ), false ),
			'action'  => array( __( 'Action', 'skillzversity-lms' ), false ),
		), '', 'desc', false );
		foreach ( $rows as $r ) {
			$user      = $users[ (int) $r->user_id ] ?? null;
			$published = 'approved' === $r->status;
			echo '<tr>';
			echo '<td><span class="sv-rp__person">' . SV_Replica_Core::avatar( $user, 28 ) . '<span class="sv-rp__person-name">' . esc_html( $user ? $user->display_name : '—' ) . '</span></span></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<td>' . esc_html( $titles[ (int) $r->course_id ] ?? ( '#' . $r->course_id ) ) . '</td>';
			echo '<td>' . self::stars( (int) $r->rating ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<td>' . esc_html( wp_trim_words( (string) $r->body, 20, '…' ) ) . '</td>';
			echo '<td>' . esc_html( SV_Replica_Core::date_fmt( $r->created_at ) ) . '</td>';
			echo '<td>';
			SV_Replica_Core::status_dropdown( 'svr_review_status', (int) $r->id, $published ? 'published' : 'unpublished', array(
				'published'   => __( 'Published', 'skillzversity-lms' ),
				'unpublished' => __( 'Unpublished', 'skillzversity-lms' ),
			) );
			echo '</td>';
			echo '<td>';
			SV_Replica_Core::kebab( array(
				array( __( 'Delete', 'skillzversity-lms' ), null, array(
					'data-svr-action' => 'svr_review_delete',
					'data-id'         => (int) $r->id,
					'data-confirm'    => __( 'Delete this review permanently?', 'skillzversity-lms' ),
					'data-reload'     => '1',
				), true ),
			) );
			echo '</td>';
			echo '</tr>';
		}
		SV_Replica_Core::table_close();
		SV_Replica_Core::pagination( $total, self::PER_PAGE, $paged );
	}

	// ---------------------------------------------------------------------
	// Sales tab
	// ---------------------------------------------------------------------

	private static function tab_sales( $range ) {
		self::range_picker( $range, array( 'tab' => 'sales' ) );
		$scan   = self::order_scan( $range );
		$totals = $scan['totals'];

		echo '<div class="sv-rp__stats">';
		$cards = array(
			__( 'Total Sales', 'skillzversity-lms' )                  => number_format_i18n( $totals['sales'] ),
			__( 'Live revenue (net of refunds)', 'skillzversity-lms' ) => SV_Replica_Core::money( $totals['revenue'] ),
			__( 'Gross live revenue', 'skillzversity-lms' )            => SV_Replica_Core::money( $totals['revenue_gross'] ?? $totals['revenue'] ),
			__( 'Refunds', 'skillzversity-lms' )                       => SV_Replica_Core::money( $totals['refunds'] ) . ' (' . number_format_i18n( $totals['refund_count'] ) . ')',
			__( 'Discounts', 'skillzversity-lms' )                     => SV_Replica_Core::money( $totals['discounts'] ),
			__( 'Migrated records (not cash)', 'skillzversity-lms' )   => SV_Replica_Core::money( $totals['legacy_net'] ?? 0 ) . ' (' . number_format_i18n( $totals['legacy_sales'] ?? 0 ) . ')',
		);
		foreach ( $cards as $label => $value ) {
			echo '<div class="sv-rp__stat"><div class="sv-rp__stat-label">' . esc_html( $label ) . '</div><div class="sv-rp__stat-value">' . esc_html( $value ) . '</div></div>';
		}
		echo '</div>';

		echo '<p class="description">' . esc_html__( 'Live revenue counts WooCommerce order totals on paid orders, net of refunds. Migrated Tutor records are historical imports, not cash received, and are excluded from revenue. Per-course revenue is net of each course refund share.', 'skillzversity-lms' ) . '</p>';
		if ( ! empty( $totals['unmapped_revenue'] ) || ! empty( $totals['other_charges'] ) ) {
			echo '<p class="description">' . esc_html( sprintf(
				/* translators: 1: unmapped product amount, 2: tax/shipping/fees amount */
				__( 'Included in live revenue: %1$s from products without a course mapping and %2$s of order-level tax/shipping/fees.', 'skillzversity-lms' ),
				SV_Replica_Core::money( $totals['unmapped_revenue'] ?? 0 ),
				SV_Replica_Core::money( $totals['other_charges'] ?? 0 )
			) ) . '</p>';
		}

		SV_Replica_Core::card_open( __( 'Sales graph', 'skillzversity-lms' ) );
		self::chart_card( $range, array(
			'earning'  => __( 'Total Earning', 'skillzversity-lms' ),
			'refund'   => __( 'Total Refund', 'skillzversity-lms' ),
			'discount' => __( 'Total Discount', 'skillzversity-lms' ),
		), 'earning' );
		SV_Replica_Core::card_close();

		$paged  = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$search = isset( $_GET['search'] ) ? sanitize_text_field( wp_unslash( $_GET['search'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$orders = $scan['orders'];
		if ( '' !== $search ) {
			$orders = array_values( array_filter( $orders, static function ( $o ) use ( $search ) {
				return false !== stripos( $o['customer_name'], $search ) || false !== stripos( implode( ' ', $o['courses'] ), $search ) || (string) $o['id'] === $search;
			} ) );
		}
		$total  = count( $orders );
		$orders = array_slice( $orders, ( $paged - 1 ) * self::PER_PAGE, self::PER_PAGE );

		echo '<form method="get">';
		echo '<input type="hidden" name="page" value="sv-reports"><input type="hidden" name="tab" value="sales">';
		foreach ( self::range_query_args( $range ) as $k => $v ) {
			echo '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
		}
		SV_Replica_Core::toolbar( array( 'search' => $search, 'search_placeholder' => __( 'Search orders…', 'skillzversity-lms' ) ) );
		echo '</form>';

		if ( ! $orders ) {
			SV_Replica_Core::empty_state();
			return;
		}
		SV_Replica_Core::table_open( array(
			'order'   => array( __( 'Order', 'skillzversity-lms' ), false ),
			'student' => array( __( 'Student', 'skillzversity-lms' ), false ),
			'course'  => array( __( 'Course', 'skillzversity-lms' ), false ),
			'date'    => array( __( 'Date', 'skillzversity-lms' ), false ),
			'amount'  => array( __( 'Amount', 'skillzversity-lms' ), false ),
			'status'  => array( __( 'Status', 'skillzversity-lms' ), false ),
		), '', 'desc', false );
		foreach ( $orders as $o ) {
			$order_url = add_query_arg( array( 'page' => 'sv-orders', 'order_id' => $o['id'] ), admin_url( 'admin.php' ) );
			$course_label = $o['courses'] ? $o['courses'][0] . ( count( $o['courses'] ) > 1 ? ' +' . ( count( $o['courses'] ) - 1 ) : '' ) : '—';
			if ( ! empty( $o['legacy'] ) ) {
				$course_label .= ' (' . __( 'migrated record', 'skillzversity-lms' ) . ')';
			}
			echo '<tr>';
			echo '<td><a href="' . esc_url( $order_url ) . '">#' . (int) $o['id'] . '</a></td>';
			echo '<td>' . esc_html( $o['customer_name'] ) . '</td>';
			echo '<td>' . esc_html( $course_label ) . '</td>';
			echo '<td>' . esc_html( SV_Replica_Core::date_fmt( $o['date'] ) ) . '</td>';
			echo '<td>' . esc_html( SV_Replica_Core::money( $o['amount'] ) ) . '</td>';
			echo '<td>' . SV_Replica_Core::status_badge( $o['status'] ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '</tr>';
		}
		SV_Replica_Core::table_close();
		SV_Replica_Core::pagination( $total, self::PER_PAGE, $paged );
	}

	// ---------------------------------------------------------------------
	// Students tab + detail
	// ---------------------------------------------------------------------

	private static function tab_students( $range ) {
		global $wpdb;
		$search        = isset( $_GET['search'] ) ? sanitize_text_field( wp_unslash( $_GET['search'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$course_filter = isset( $_GET['course_filter'] ) ? absint( wp_unslash( $_GET['course_filter'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$paged         = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$reg_from      = isset( $_GET['reg_from'] ) ? sanitize_text_field( wp_unslash( $_GET['reg_from'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$reg_to        = isset( $_GET['reg_to'] ) ? sanitize_text_field( wp_unslash( $_GET['reg_to'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		$table = SV_DB::table( 'enrollments' );
		$where = '1=1' . self::scope_sql( 'e.course_id' );
		if ( $course_filter ) {
			$where .= $wpdb->prepare( ' AND e.course_id = %d', $course_filter ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		if ( '' !== $search ) {
			$where .= $wpdb->prepare( ' AND (u.display_name LIKE %s OR u.user_email LIKE %s OR u.user_login LIKE %s)', '%' . $wpdb->esc_like( $search ) . '%', '%' . $wpdb->esc_like( $search ) . '%', '%' . $wpdb->esc_like( $search ) . '%' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		if ( $reg_from ) {
			$reg_from_utc = self::utc_bounds( array( 'from' => $reg_from, 'to' => $reg_from ) );
			$where .= $wpdb->prepare( ' AND u.user_registered >= %s', $reg_from_utc[0] ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		if ( $reg_to ) {
			$reg_to_utc = self::utc_bounds( array( 'from' => $reg_to, 'to' => $reg_to ) );
			$where .= $wpdb->prepare( ' AND u.user_registered < %s', $reg_to_utc[1] ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		$total = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT e.user_id) FROM {$table} e JOIN {$wpdb->users} u ON u.ID = e.user_id WHERE {$where}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows  = $wpdb->get_results( "SELECT u.ID, u.display_name, u.user_email, u.user_registered, COUNT(DISTINCT e.course_id) AS courses_taken FROM {$table} e JOIN {$wpdb->users} u ON u.ID = e.user_id WHERE {$where} GROUP BY u.ID ORDER BY u.display_name ASC LIMIT " . self::PER_PAGE . ' OFFSET ' . ( ( $paged - 1 ) * self::PER_PAGE ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$users = self::users_map( array_map( static function ( $r ) { return (int) $r->ID; }, (array) $rows ) );

		$course_options = array( '0' => __( 'All Courses', 'skillzversity-lms' ) );
		foreach ( self::scoped_courses() as $c ) {
			$course_options[ (string) $c->ID ] = $c->post_title;
		}
		ob_start();
		SV_Replica_Core::counted_select( 'course_filter', (string) $course_filter, $course_options, __( 'Course', 'skillzversity-lms' ) );
		SV_Replica_Core::date_field( 'reg_from', $reg_from, __( 'Registered from', 'skillzversity-lms' ) );
		SV_Replica_Core::date_field( 'reg_to', $reg_to, __( 'Registered to', 'skillzversity-lms' ) );
		$filters_html = ob_get_clean();

		echo '<form method="get">';
		echo '<input type="hidden" name="page" value="sv-reports"><input type="hidden" name="tab" value="students">';
		foreach ( self::range_query_args( $range ) as $k => $v ) {
			echo '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
		}
		SV_Replica_Core::toolbar( array(
			'search'             => $search,
			'search_placeholder' => __( 'Search students…', 'skillzversity-lms' ),
			'filters_html'       => $filters_html,
			'has_filters'        => $course_filter || $reg_from || $reg_to,
		) );
		echo '</form>';

		if ( ! $rows ) {
			SV_Replica_Core::empty_state();
			return;
		}
		SV_Replica_Core::table_open( array(
			'name'    => array( __( 'Name', 'skillzversity-lms' ), false ),
			'email'   => array( __( 'Email', 'skillzversity-lms' ), false ),
			'date'    => array( __( 'Registration Date', 'skillzversity-lms' ), false ),
			'courses' => array( __( 'Course Taken', 'skillzversity-lms' ), false ),
			'action'  => array( __( 'Action', 'skillzversity-lms' ), false ),
		), '', 'desc', false );
		foreach ( $rows as $row ) {
			$user   = $users[ (int) $row->ID ] ?? null;
			$detail = self::page_url( array_merge( array( 'tab' => 'students', 'student_id' => (int) $row->ID ), self::range_query_args( $range ) ) );
			echo '<tr>';
			echo '<td><span class="sv-rp__person">' . SV_Replica_Core::avatar( $user, 32 ) . '<span class="sv-rp__person-name"><a href="' . esc_url( $detail ) . '">' . esc_html( $row->display_name ) . '</a></span></span></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<td>' . esc_html( $row->user_email ) . '</td>';
			echo '<td>' . esc_html( SV_Replica_Core::date_fmt( $row->user_registered ) ) . '</td>';
			echo '<td>' . esc_html( number_format_i18n( (int) $row->courses_taken ) ) . '</td>';
			echo '<td><a class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" href="' . esc_url( $detail ) . '">' . esc_html__( 'Details', 'skillzversity-lms' ) . '</a></td>';
			echo '</tr>';
		}
		SV_Replica_Core::table_close();
		SV_Replica_Core::pagination( $total, self::PER_PAGE, $paged );
	}

	/** Scoped item ID sets for a student/course computations. */
	private static function course_item_groups( $course_id ) {
		$groups = array( 'lessons' => array(), 'quizzes' => array(), 'assignments' => array() );
		foreach ( SV_CPT::get_curriculum( $course_id ) as $topic ) {
			foreach ( $topic['items'] as $item ) {
				$id = (int) $item['id'];
				if ( 'quiz' === $item['type'] ) {
					$groups['quizzes'][] = $id;
				} elseif ( 'lesson' === $item['type'] ) {
					if ( class_exists( 'SV_P2_Assignments' ) && SV_P2_Assignments::is_assignment( $id ) ) {
						$groups['assignments'][] = $id;
					} else {
						$groups['lessons'][] = $id;
					}
				}
			}
		}
		return $groups;
	}

	private static function student_detail( $student_id, $range ) {
		$user = get_userdata( $student_id );
		if ( ! $user ) {
			SV_Replica_Core::empty_state( __( 'Student not found.', 'skillzversity-lms' ) );
			return;
		}
		global $wpdb;
		$enrollments_t = SV_DB::table( 'enrollments' );
		$scope_sql     = self::scope_sql( 'course_id' );
		$enrollments   = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$enrollments_t} WHERE user_id = %d{$scope_sql} ORDER BY enrolled_at DESC", $student_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( null !== self::scope_ids() && ! $enrollments ) {
			SV_Replica_Core::empty_state( __( 'This student is not enrolled in any of your courses.', 'skillzversity-lms' ) );
			return;
		}

		echo '<a class="sv-rp__back" href="' . esc_url( self::page_url( array_merge( array( 'tab' => 'students' ), self::range_query_args( $range ) ) ) ) . '">← ' . esc_html__( 'Back to Students', 'skillzversity-lms' ) . '</a>';

		$profile_url = get_author_posts_url( $student_id );
		if ( ! $profile_url ) {
			$profile_url = admin_url( 'user-edit.php?user_id=' . $student_id );
		}
		echo '<div class="sv-rp__card svr-student-head">';
		echo SV_Replica_Core::avatar( $user, 64 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<div><h2 class="svr-course-title">' . esc_html( $user->display_name ) . '</h2>';
		echo '<dl class="svr-student-meta">';
		echo '<div><dt>' . esc_html__( 'Email', 'skillzversity-lms' ) . '</dt><dd>' . esc_html( $user->user_email ) . '</dd></div>';
		echo '<div><dt>' . esc_html__( 'User Name', 'skillzversity-lms' ) . '</dt><dd>' . esc_html( $user->user_login ) . '</dd></div>';
		echo '<div><dt>' . esc_html__( 'Registered at', 'skillzversity-lms' ) . '</dt><dd>' . esc_html( SV_Replica_Core::date_fmt( $user->user_registered ) ) . '</dd></div>';
		echo '</dl>';
		echo '<p><a class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" href="' . esc_url( $profile_url ) . '" target="_blank" rel="noopener">' . esc_html__( 'View Profile', 'skillzversity-lms' ) . '</a></p>';
		echo '</div></div>';

		// 8 stat cards (scoped).
		$course_ids = array_map( static function ( $e ) { return (int) $e->course_id; }, (array) $enrollments );
		$stats      = self::student_stats( $student_id, $course_ids, $enrollments );
		echo '<div class="sv-rp__stats">';
		$cards = array(
			__( 'Enrolled', 'skillzversity-lms' )              => $stats['enrolled'],
			__( 'Completed', 'skillzversity-lms' )             => $stats['completed'],
			__( 'In Progress', 'skillzversity-lms' )           => $stats['in_progress'],
			__( 'Reviews Placed', 'skillzversity-lms' )        => $stats['reviews'],
			__( 'Total Lessons completed', 'skillzversity-lms' ) => $stats['lessons_done'],
			__( 'Quizzes Taken', 'skillzversity-lms' )         => $stats['quizzes_taken'],
			__( 'Assignments submitted', 'skillzversity-lms' ) => $stats['assignments'],
			__( 'Questions asked', 'skillzversity-lms' )       => $stats['questions'],
		);
		foreach ( $cards as $label => $value ) {
			echo '<div class="sv-rp__stat"><div class="sv-rp__stat-label">' . esc_html( $label ) . '</div><div class="sv-rp__stat-value">' . esc_html( number_format_i18n( $value ) ) . '</div></div>';
		}
		echo '</div>';

		SV_Replica_Core::card_open( __( 'Courses', 'skillzversity-lms' ) );
		if ( ! $enrollments ) {
			SV_Replica_Core::empty_state( __( 'This student has not enrolled in any course yet.', 'skillzversity-lms' ) );
		} else {
			$titles = self::course_titles( $course_ids );
			SV_Replica_Core::table_open( array(
				'course'     => array( __( 'Course', 'skillzversity-lms' ), false ),
				'date'       => array( __( 'Enroll Date', 'skillzversity-lms' ), false ),
				'lesson'     => array( __( 'Lesson', 'skillzversity-lms' ), false ),
				'quiz'       => array( __( 'Quiz', 'skillzversity-lms' ), false ),
				'assignment' => array( __( 'Assignment', 'skillzversity-lms' ), false ),
				'progress'   => array( __( 'Progress', 'skillzversity-lms' ), false ),
				'action'     => array( __( 'Action', 'skillzversity-lms' ), false ),
			), '', 'desc', false );
			foreach ( $enrollments as $enrollment ) {
				$cid       = (int) $enrollment->course_id;
				$groups    = self::course_item_groups( $cid );
				$completed = SV_Progress::completed_item_ids( $student_id, $cid );
				$count     = static function ( $ids ) use ( $completed ) {
					return count( array_intersect( $ids, $completed ) );
				};
				$percent = SV_Progress::course_percent( $student_id, $cid );
				$row_id  = 'svr-student-course-' . $cid;
				echo '<tr data-svr-student-course="' . $cid . '">';
				echo '<td>' . esc_html( $titles[ $cid ] ?? ( '#' . $cid ) ) . '</td>';
				echo '<td>' . esc_html( SV_Replica_Core::date_fmt( $enrollment->enrolled_at ) ) . '</td>';
				echo '<td data-svr-count="lessons">' . esc_html( $count( $groups['lessons'] ) . '/' . count( $groups['lessons'] ) ) . '</td>';
				echo '<td data-svr-count="quizzes">' . esc_html( $count( $groups['quizzes'] ) . '/' . count( $groups['quizzes'] ) ) . '</td>';
				echo '<td data-svr-count="assignments">' . esc_html( $count( $groups['assignments'] ) . '/' . count( $groups['assignments'] ) ) . '</td>';
				echo '<td><span class="svr-progress-cell"><span class="sv-rp__progress"><span class="sv-rp__progress-bar" data-svr-progress-bar style="width:' . (int) $percent . '%"></span></span> <span data-svr-progress-text>' . esc_html( $percent . '%' ) . '</span></span></td>';
				echo '<td><button type="button" class="sv-rp__expand-btn" data-svr-expand="' . esc_attr( $row_id ) . '" aria-label="' . esc_attr__( 'Expand course items', 'skillzversity-lms' ) . '">▾</button> ';
				echo '<button type="button" class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" data-svr-action="svr_student_reset_progress" data-id="' . (int) $student_id . '" data-student-id="' . (int) $student_id . '" data-course-id="' . $cid . '" data-confirm="' . esc_attr__( 'Reset this student\'s progress in this course? All lesson, quiz and assignment completions will be cleared.', 'skillzversity-lms' ) . '" data-reload="1">' . esc_html__( 'Reset Progress', 'skillzversity-lms' ) . '</button></td>';
				echo '</tr>';
				echo '<tr class="sv-rp__hidden-row" id="' . esc_attr( $row_id ) . '" hidden><td colspan="7">';
				echo '<div class="svr-item-columns">';
				$columns = array(
					'lessons'     => __( 'Lesson', 'skillzversity-lms' ),
					'quizzes'     => __( 'Quiz', 'skillzversity-lms' ),
					'assignments' => __( 'Assignment', 'skillzversity-lms' ),
				);
				foreach ( $columns as $key => $label ) {
					echo '<div class="svr-item-column"><h4>' . esc_html( $label ) . '</h4>';
					if ( ! $groups[ $key ] ) {
						echo '<p class="sv-rp__muted">' . esc_html__( 'None', 'skillzversity-lms' ) . '</p>';
					}
					foreach ( $groups[ $key ] as $item_id ) {
						$done = in_array( $item_id, $completed, true );
						echo '<label class="svr-item-check"><input type="checkbox" data-svr-toggle-item data-student-id="' . (int) $student_id . '" data-course-id="' . $cid . '" data-item-id="' . (int) $item_id . '"' . checked( $done, true, false ) . '> <span>' . esc_html( get_the_title( $item_id ) ?: ( '#' . $item_id ) ) . '</span></label>';
					}
					echo '</div>';
				}
				echo '</div></td></tr>';
			}
			SV_Replica_Core::table_close();
		}
		SV_Replica_Core::card_close();

		SV_Replica_Core::card_open( __( 'Reviews', 'skillzversity-lms' ) );
		$reviews_t = SV_DB::table( 'reviews' );
		$reviews   = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$reviews_t} WHERE user_id = %d{$scope_sql} ORDER BY created_at DESC", $student_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $reviews ) {
			SV_Replica_Core::empty_state( __( 'This student has not placed any reviews yet.', 'skillzversity-lms' ) );
		} else {
			$titles = self::course_titles( array_map( static function ( $r ) { return (int) $r->course_id; }, $reviews ) );
			foreach ( $reviews as $r ) {
				echo '<div class="svr-review-item">';
				echo '<strong>' . esc_html( $titles[ (int) $r->course_id ] ?? ( '#' . $r->course_id ) ) . '</strong> ';
				echo self::stars( (int) $r->rating ) . ' '; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo SV_Replica_Core::status_badge( 'approved' === $r->status ? 'published' : 'pending' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo '<p class="svr-review-body">' . esc_html( (string) $r->body ) . '</p>';
				echo '<p class="sv-rp__muted">' . esc_html( SV_Replica_Core::date_fmt( $r->created_at ) ) . '</p>';
				echo '</div>';
			}
		}
		SV_Replica_Core::card_close();
	}

	private static function student_stats( $student_id, $course_ids, $enrollments ) {
		global $wpdb;
		$stats = array( 'enrolled' => count( $enrollments ), 'completed' => 0, 'in_progress' => 0, 'reviews' => 0, 'lessons_done' => 0, 'quizzes_taken' => 0, 'assignments' => 0, 'questions' => 0 );
		foreach ( $enrollments as $e ) {
			if ( 'completed' === $e->status ) {
				$stats['completed']++;
			} elseif ( 'active' === $e->status ) {
				$stats['in_progress']++;
			}
		}
		if ( ! $course_ids ) {
			return $stats;
		}
		$in = implode( ',', array_map( 'intval', $course_ids ) );
		$stats['reviews'] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . SV_DB::table( 'reviews' ) . " WHERE user_id = %d AND course_id IN ({$in})", $student_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// Lessons completed excludes assignment-type lessons.
		$assignment_ids = array();
		$quiz_ids       = array();
		$lesson_ids     = array();
		foreach ( $course_ids as $cid ) {
			$groups         = self::course_item_groups( $cid );
			$assignment_ids = array_merge( $assignment_ids, $groups['assignments'] );
			$quiz_ids       = array_merge( $quiz_ids, $groups['quizzes'] );
			$lesson_ids     = array_merge( $lesson_ids, $groups['lessons'] );
		}
		$progress = SV_DB::table( 'progress' );
		if ( $lesson_ids ) {
			$stats['lessons_done'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$progress} WHERE user_id = %d AND status = 'completed' AND item_id IN (" . implode( ',', array_map( 'intval', $lesson_ids ) ) . ')', $student_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		$attempts = SV_DB::table( 'quiz_attempts' );
		$quiz_where = $quiz_ids ? " OR quiz_id IN (" . implode( ',', array_map( 'intval', $quiz_ids ) ) . ')' : '';
		$stats['quizzes_taken'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$attempts} WHERE user_id = %d AND (course_id IN ({$in}){$quiz_where})", $student_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$submissions = SV_DB::table( 'assignment_submissions' );
		$assign_where = $assignment_ids ? " OR lesson_id IN (" . implode( ',', array_map( 'intval', $assignment_ids ) ) . ')' : '';
		$stats['assignments'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$submissions} WHERE user_id = %d AND (course_id IN ({$in}){$assign_where})", $student_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$qa = SV_DB::table( 'qa' );
		$all_lessons = array_merge( $lesson_ids, $assignment_ids );
		$qa_where = $all_lessons ? " OR lesson_id IN (" . implode( ',', array_map( 'intval', $all_lessons ) ) . ')' : '';
		$stats['questions'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$qa} WHERE user_id = %d AND parent_id = 0 AND (course_id IN ({$in}){$qa_where})", $student_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $stats;
	}

	// ---------------------------------------------------------------------
	// AJAX
	// ---------------------------------------------------------------------

	public static function ajax_series() {
		SV_Replica_Core::check_ajax( 'sv_view_financial_reports' );
		$metric    = isset( $_POST['metric'] ) ? sanitize_key( wp_unslash( $_POST['metric'] ) ) : 'earning'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in check_ajax.
		$course_id = isset( $_POST['course_id'] ) ? absint( wp_unslash( $_POST['course_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( $course_id && ! SV_Replica_Core::can_manage_course( $course_id ) ) {
			SV_Replica_Core::json_err( __( 'You do not have access to this course.', 'skillzversity-lms' ), 403 );
		}
		$range  = self::range_from_params(
			isset( $_POST['range'] ) ? sanitize_key( wp_unslash( $_POST['range'] ) ) : '30', // phpcs:ignore WordPress.Security.NonceVerification.Missing
			isset( $_POST['from'] ) ? sanitize_text_field( wp_unslash( $_POST['from'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing
			isset( $_POST['to'] ) ? sanitize_text_field( wp_unslash( $_POST['to'] ) ) : '' // phpcs:ignore WordPress.Security.NonceVerification.Missing
		);
		$series = self::series( $metric, $range, $course_id );
		$total  = array_sum( array_map( static function ( $p ) { return (float) $p[1]; }, $series ) );
		$is_money = in_array( $metric, array( 'earning', 'refund', 'discount' ), true );
		SV_Replica_Core::json_ok( array(
			'series' => $series,
			'html'   => SV_Replica_Core::line_chart( $series ),
			'total'  => $is_money ? SV_Replica_Core::money( $total ) : number_format_i18n( $total ),
		) );
	}

	public static function ajax_review_status() {
		SV_Replica_Core::check_ajax( 'sv_view_learning_reports' );
		$id     = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$status = isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		global $wpdb;
		$table  = SV_DB::table( 'reviews' );
		$review = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $review ) {
			SV_Replica_Core::json_err( __( 'Review not found.', 'skillzversity-lms' ), 404 );
		}
		if ( ! SV_Replica_Core::can_manage_course( (int) $review->course_id ) ) {
			SV_Replica_Core::json_err( __( 'You do not have access to this course.', 'skillzversity-lms' ), 403 );
		}
		// Tutor Published/Unpublished -> Phase 2 approved/pending.
		$mapped = 'published' === $status ? 'approved' : ( 'unpublished' === $status ? 'pending' : '' );
		if ( '' === $mapped ) {
			SV_Replica_Core::json_err( __( 'Invalid status.', 'skillzversity-lms' ) );
		}
		$result = SV_P2_Reviews::moderate( get_current_user_id(), $id, $mapped );
		if ( is_wp_error( $result ) ) {
			SV_Replica_Core::json_err( $result->get_error_message() );
		}
		$agg = self::sync_rating_meta( (int) $review->course_id );
		self::bump_cache();
		SV_Replica_Core::json_ok( array( 'rating' => $agg ), 'approved' === $mapped ? __( 'Review published.', 'skillzversity-lms' ) : __( 'Review unpublished.', 'skillzversity-lms' ) );
	}

	public static function ajax_review_delete() {
		SV_Replica_Core::check_ajax( 'sv_view_learning_reports' );
		$id = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		global $wpdb;
		$table  = SV_DB::table( 'reviews' );
		$review = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $review ) {
			SV_Replica_Core::json_err( __( 'Review not found.', 'skillzversity-lms' ), 404 );
		}
		if ( ! SV_Replica_Core::can_manage_course( (int) $review->course_id ) ) {
			SV_Replica_Core::json_err( __( 'You do not have access to this course.', 'skillzversity-lms' ), 403 );
		}
		$result = SV_P2_Reviews::delete( get_current_user_id(), $id );
		if ( is_wp_error( $result ) ) {
			SV_Replica_Core::json_err( $result->get_error_message() );
		}
		self::sync_rating_meta( (int) $review->course_id );
		self::bump_cache();
		SV_Replica_Core::json_ok( array( 'reload' => true ), __( 'Review deleted.', 'skillzversity-lms' ) );
	}

	/** Recompute enrollment completion after an admin progress change. */
	private static function recompute_completion( $student_id, $course_id ) {
		global $wpdb;
		$percent    = SV_Progress::course_percent( $student_id, $course_id );
		$fully      = SV_Progress::is_fully_complete( $student_id, $course_id );
		$enrollment = SV_Enrollment::get_enrollment( $student_id, $course_id );
		$note       = '';
		$completed  = $enrollment && 'completed' === $enrollment->status;
		if ( $fully && $enrollment && ! $completed ) {
			SV_Enrollment::mark_completed( $student_id, $course_id );
			$completed = true;
			$note      = __( 'Course completed.', 'skillzversity-lms' );
			if ( class_exists( 'SV_Certificates' ) && SV_Certificates::is_enabled() ) {
				$issued = SV_Certificates::issue( $student_id, $course_id );
				$note  .= is_wp_error( $issued )
					? ' ' . __( 'The student is eligible for a certificate.', 'skillzversity-lms' )
					: ' ' . sprintf( __( 'Certificate issued (%s).', 'skillzversity-lms' ), $issued['code'] );
			} else {
				$note .= ' ' . __( 'The student is eligible for a certificate.', 'skillzversity-lms' );
			}
		} elseif ( ! $fully && $completed ) {
			$wpdb->update( SV_DB::table( 'enrollments' ), array( 'status' => 'active', 'completed_at' => null ), array( 'user_id' => (int) $student_id, 'course_id' => (int) $course_id ), array( '%s', '%s' ), array( '%d', '%d' ) );
			$completed = false;
			$note      = __( 'Course reopened. Any certificate already issued remains on record.', 'skillzversity-lms' );
		}
		$groups    = self::course_item_groups( $course_id );
		$done_ids  = SV_Progress::completed_item_ids( $student_id, $course_id );
		$count     = static function ( $ids ) use ( $done_ids ) {
			return count( array_intersect( $ids, $done_ids ) ) . '/' . count( $ids );
		};
		return array(
			'percent'   => $percent,
			'completed' => $completed,
			'note'      => $note,
			'counts'    => array(
				'lessons'     => $count( $groups['lessons'] ),
				'quizzes'     => $count( $groups['quizzes'] ),
				'assignments' => $count( $groups['assignments'] ),
			),
		);
	}

	public static function ajax_toggle_item() {
		SV_Replica_Core::check_ajax( 'sv_view_learning_reports' );
		$student_id = isset( $_POST['student_id'] ) ? absint( wp_unslash( $_POST['student_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$course_id  = isset( $_POST['course_id'] ) ? absint( wp_unslash( $_POST['course_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$item_id    = isset( $_POST['item_id'] ) ? absint( wp_unslash( $_POST['item_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$completed  = isset( $_POST['completed'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['completed'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! $student_id || ! $course_id || ! $item_id ) {
			SV_Replica_Core::json_err( __( 'Missing student, course or item.', 'skillzversity-lms' ) );
		}
		if ( ! SV_Replica_Core::can_manage_course( $course_id ) ) {
			SV_Replica_Core::json_err( __( 'You do not have access to this course.', 'skillzversity-lms' ), 403 );
		}
		if ( ! SV_Enrollment::get_enrollment( $student_id, $course_id ) ) {
			SV_Replica_Core::json_err( __( 'This student is not enrolled in the course.', 'skillzversity-lms' ) );
		}
		if ( ! in_array( $item_id, SV_CPT::course_item_ids( $course_id ), true ) ) {
			SV_Replica_Core::json_err( __( 'That item does not belong to this course.', 'skillzversity-lms' ) );
		}
		$item = get_post( $item_id );
		if ( ! $item || ! in_array( $item->post_type, array( 'sv_lesson', 'sv_quiz' ), true ) ) {
			SV_Replica_Core::json_err( __( 'Invalid course item.', 'skillzversity-lms' ) );
		}
		global $wpdb;
		$table = SV_DB::table( 'progress' );
		if ( $completed ) {
			// Admin override: writes the progress row directly (quiz pass /
			// video gates are student-facing rules, not admin corrections).
			$existing = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE user_id = %d AND item_id = %d", $student_id, $item_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( ! $existing ) {
				$wpdb->insert( $table, array(
					'user_id'      => $student_id,
					'course_id'    => $course_id,
					'item_id'      => $item_id,
					'item_type'    => 'sv_quiz' === $item->post_type ? 'quiz' : 'lesson',
					'status'       => 'completed',
					'completed_at' => current_time( 'mysql' ),
				), array( '%d', '%d', '%d', '%s', '%s', '%s' ) );
			}
		} else {
			$wpdb->delete( $table, array( 'user_id' => $student_id, 'item_id' => $item_id ), array( '%d', '%d' ) );
		}
		$result = self::recompute_completion( $student_id, $course_id );
		self::bump_cache();
		$message = $completed ? __( 'Marked complete.', 'skillzversity-lms' ) : __( 'Marked incomplete.', 'skillzversity-lms' );
		if ( $completed && 'sv_quiz' === $item->post_type ) {
			$message .= ' ' . __( 'Admin override: no quiz attempt was recorded.', 'skillzversity-lms' );
		}
		if ( $result['note'] ) {
			$message .= ' ' . $result['note'];
		}
		SV_Replica_Core::json_ok( $result, $message );
	}

	public static function ajax_reset_progress() {
		SV_Replica_Core::check_ajax( 'sv_view_learning_reports' );
		$student_id = isset( $_POST['student_id'] ) ? absint( wp_unslash( $_POST['student_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! $student_id && isset( $_POST['id'] ) ) {
			$student_id = absint( wp_unslash( $_POST['id'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		}
		$course_id = isset( $_POST['course_id'] ) ? absint( wp_unslash( $_POST['course_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! $student_id || ! $course_id ) {
			SV_Replica_Core::json_err( __( 'Missing student or course.', 'skillzversity-lms' ) );
		}
		if ( ! SV_Replica_Core::can_manage_course( $course_id ) ) {
			SV_Replica_Core::json_err( __( 'You do not have access to this course.', 'skillzversity-lms' ), 403 );
		}
		if ( ! SV_Enrollment::get_enrollment( $student_id, $course_id ) ) {
			SV_Replica_Core::json_err( __( 'This student is not enrolled in the course.', 'skillzversity-lms' ) );
		}
		global $wpdb;
		$wpdb->delete( SV_DB::table( 'progress' ), array( 'user_id' => $student_id, 'course_id' => $course_id ), array( '%d', '%d' ) );
		$wpdb->update( SV_DB::table( 'enrollments' ), array( 'status' => 'active', 'completed_at' => null ), array( 'user_id' => $student_id, 'course_id' => $course_id ), array( '%s', '%s' ), array( '%d', '%d' ) );
		self::bump_cache();
		SV_Replica_Core::json_ok( array( 'percent' => 0, 'reload' => true ), __( 'Progress reset. Any certificate already issued remains on record.', 'skillzversity-lms' ) );
	}
}
