<?php
/**
 * Skillzversity LMS — Tutor-style admin replica: Instructors +
 * Withdraw Requests (segments 15–16).
 *
 * Instructor universe: sv_instructor / tutor_instructor role holders,
 * Phase 2 application users, instructors of record on courses (author,
 * _sv_instructor_id, _sv_instructors), earners in the Phase 2 ledger,
 * and legacy Tutor instructor status holders.
 *
 * Status model: user meta _sv_instructor_status (pending/approved/
 * blocked) wins; then the latest Phase 2 application (rejected counts
 * as pending so it can be re-reviewed; application-only rejected users
 * are hidden); then legacy _tutor_instructor_status; else approved.
 * Approved grants the sv_instructor role. Blocked/Pending remove it
 * (subscriber is added when the user would be left role-less).
 * Administrators can never be blocked or stripped of roles.
 *
 * Money: balances replicate SV_P2_Instructors::balance() math in two
 * batched GROUP BY queries (withdrawable = available − committed
 * pending/approved/paid withdrawals). Withdrawal decisions go through
 * SV_P2_Instructors::process_withdrawal(), so approving cannot
 * double-deduct: funds are committed at request time, rejecting
 * releases them, paid stays committed.
 *
 * Commission: per-instructor meta _sv_commission_type (default /
 * percent / fixed) + _sv_commission_value. Percent syncs to the Phase 2
 * meta sv_commission_percent so the ledger math is untouched. Fixed
 * (a flat amount per course sale, capped at the sale gross) is applied
 * by a post-ledger adjustment that mirrors Phase 2's platform-fee
 * deduction; percent/default rows are never modified.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_Replica_Instructors {

	const PER_PAGE = 20;

	public static function register() {
		add_action( 'wp_ajax_svr_instructor_get', array( __CLASS__, 'ajax_get' ) );
		add_action( 'wp_ajax_svr_instructor_save', array( __CLASS__, 'ajax_save' ) );
		add_action( 'wp_ajax_svr_instructor_create', array( __CLASS__, 'ajax_create' ) );
		add_action( 'wp_ajax_svr_instructor_status', array( __CLASS__, 'ajax_status' ) );
		add_action( 'wp_ajax_svr_withdraw_details', array( __CLASS__, 'ajax_withdraw_details' ) );
		add_action( 'wp_ajax_svr_withdraw_action', array( __CLASS__, 'ajax_withdraw_action' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_media' ) );
		// Fixed-commission ledger adjustment (runs after Phase 2 records).
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'apply_fixed_commission' ), 30 );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'apply_fixed_commission' ), 30 );
		add_action( 'woocommerce_payment_complete', array( __CLASS__, 'apply_fixed_commission' ), 30 );
	}

	public static function enqueue_media() {
		if ( 'sv-instructors' === SV_Replica_Core::current_page() ) {
			wp_enqueue_media();
			wp_enqueue_editor();
		}
	}

	// ---------------------------------------------------------------------
	// Instructor universe + status
	// ---------------------------------------------------------------------

	/** All user IDs that count as instructors (any signal). */
	public static function instructor_ids() {
		global $wpdb;
		$ids = array();
		$add = static function ( $list ) use ( &$ids ) {
			foreach ( (array) $list as $id ) {
				$ids[ (int) $id ] = true;
			}
		};
		$add( get_users( array( 'role__in' => array( 'sv_instructor', 'tutor_instructor' ), 'fields' => 'ID' ) ) );
		$add( $wpdb->get_col( "SELECT DISTINCT user_id FROM {$wpdb->usermeta} WHERE meta_key IN ('_sv_instructor_status', '_tutor_instructor_status')" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$add( $wpdb->get_col( 'SELECT DISTINCT user_id FROM ' . SV_DB::table( 'instructor_applications' ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$add( $wpdb->get_col( "SELECT DISTINCT post_author FROM {$wpdb->posts} WHERE post_type = 'sv_course' AND post_status NOT IN ('trash','auto-draft')" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$add( $wpdb->get_col( "SELECT DISTINCT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_sv_instructor_id' AND meta_value != '' AND meta_value != '0'" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$add( $wpdb->get_col( 'SELECT DISTINCT instructor_id FROM ' . SV_DB::table( 'earnings' ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( (array) $wpdb->get_col( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_sv_instructors'" ) as $value ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$list = maybe_unserialize( $value );
			if ( is_array( $list ) ) {
				$add( $list );
			}
		}
		$ids = array_keys( $ids );
		// Hide application-only users whose application was rejected.
		$visible = array();
		foreach ( $ids as $id ) {
			if ( self::is_hidden_rejected( $id ) ) {
				continue;
			}
			$visible[] = $id;
		}
		return $visible;
	}

	private static function latest_application( $user_id ) {
		global $wpdb;
		$table = SV_DB::table( 'instructor_applications' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE user_id = %d ORDER BY created_at DESC, id DESC LIMIT 1", (int) $user_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	private static function is_hidden_rejected( $user_id ) {
		$app = self::latest_application( $user_id );
		if ( ! $app || 'rejected' !== $app->status ) {
			return false;
		}
		if ( '' !== (string) get_user_meta( $user_id, '_sv_instructor_status', true ) ) {
			return false;
		}
		$user = get_userdata( $user_id );
		if ( $user && array_intersect( array( 'sv_instructor', 'tutor_instructor' ), (array) $user->roles ) ) {
			return false;
		}
		global $wpdb;
		$has_course = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'sv_course' AND post_author = %d", (int) $user_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$has_earning = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . SV_DB::table( 'earnings' ) . ' WHERE instructor_id = %d', (int) $user_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return ! $has_course && ! $has_earning;
	}

	/** pending | approved | blocked */
	public static function status_of( $user_id ) {
		$meta = (string) get_user_meta( $user_id, '_sv_instructor_status', true );
		if ( in_array( $meta, array( 'pending', 'approved', 'blocked' ), true ) ) {
			return $meta;
		}
		$app = self::latest_application( $user_id );
		if ( $app ) {
			if ( 'approved' === $app->status ) {
				return 'approved';
			}
			return 'pending'; // pending + rejected (re-reviewable).
		}
		$legacy = (string) get_user_meta( $user_id, '_tutor_instructor_status', true );
		if ( in_array( $legacy, array( 'pending', 'approved', 'blocked' ), true ) ) {
			return $legacy;
		}
		return 'approved';
	}

	/** Course counts per instructor (author / _sv_instructor_id / _sv_instructors). */
	private static function course_counts( $user_ids ) {
		global $wpdb;
		$counts = array_fill_keys( array_map( 'intval', $user_ids ), 0 );
		$courses = $wpdb->get_results( "SELECT ID, post_author FROM {$wpdb->posts} WHERE post_type = 'sv_course' AND post_status NOT IN ('trash','auto-draft')" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$meta_rows = $wpdb->get_results( "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_key IN ('_sv_instructor_id','_sv_instructors')" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$by_course = array();
		foreach ( (array) $meta_rows as $row ) {
			if ( '_sv_instructor_id' === $row->meta_key && (int) $row->meta_value ) {
				$by_course[ (int) $row->post_id ][] = (int) $row->meta_value;
			} elseif ( '_sv_instructors' === $row->meta_key ) {
				$list = maybe_unserialize( $row->meta_value );
				if ( is_array( $list ) ) {
					foreach ( $list as $uid ) {
						$by_course[ (int) $row->post_id ][] = (int) $uid;
					}
				}
			}
		}
		foreach ( (array) $courses as $course ) {
			$instructors = array_unique( array_merge( array( (int) $course->post_author ), $by_course[ (int) $course->ID ] ?? array() ) );
			foreach ( $instructors as $uid ) {
				if ( isset( $counts[ $uid ] ) ) {
					$counts[ $uid ]++;
				}
			}
		}
		return $counts;
	}

	/** Instructor IDs teaching one course (for the course filter). */
	private static function course_instructor_ids( $course_id ) {
		$ids = array();
		$course = get_post( $course_id );
		if ( $course ) {
			$ids[] = (int) $course->post_author;
		}
		$single = (int) get_post_meta( $course_id, '_sv_instructor_id', true );
		if ( $single ) {
			$ids[] = $single;
		}
		$multi = get_post_meta( $course_id, '_sv_instructors', true );
		if ( is_array( $multi ) ) {
			$ids = array_merge( $ids, array_map( 'intval', $multi ) );
		}
		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/** Batched balances replicating SV_P2_Instructors::balance() math. */
	private static function balances( $user_ids ) {
		global $wpdb;
		$out = array();
		foreach ( $user_ids as $uid ) {
			$out[ (int) $uid ] = array( 'earnings' => 0.0, 'withdrawal' => 0.0, 'balance' => 0.0 );
		}
		if ( ! $user_ids ) {
			return $out;
		}
		$in = implode( ',', array_map( 'intval', $user_ids ) );
		$earnings_t = SV_DB::table( 'earnings' );
		$rows = $wpdb->get_results( "SELECT instructor_id, status, SUM(amount) AS total FROM {$earnings_t} WHERE instructor_id IN ({$in}) GROUP BY instructor_id, status" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$available = array();
		foreach ( (array) $rows as $r ) {
			$uid = (int) $r->instructor_id;
			if ( 'available' === $r->status ) {
				$available[ $uid ] = (float) $r->total;
				$out[ $uid ]['earnings'] += (float) $r->total;
			} elseif ( 'pending' === $r->status ) {
				$out[ $uid ]['earnings'] += (float) $r->total;
			}
		}
		$withdrawals_t = SV_DB::table( 'withdrawals' );
		$rows = $wpdb->get_results( "SELECT instructor_id, status, SUM(amount) AS total FROM {$withdrawals_t} WHERE instructor_id IN ({$in}) GROUP BY instructor_id, status" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$committed = array();
		foreach ( (array) $rows as $r ) {
			if ( in_array( $r->status, array( 'pending', 'approved', 'paid' ), true ) ) {
				$committed[ (int) $r->instructor_id ] = ( $committed[ (int) $r->instructor_id ] ?? 0 ) + (float) $r->total;
				$out[ (int) $r->instructor_id ]['withdrawal'] += (float) $r->total;
			}
		}
		foreach ( $out as $uid => $row ) {
			$out[ $uid ]['balance'] = max( 0, ( $available[ $uid ] ?? 0 ) - ( $committed[ $uid ] ?? 0 ) );
		}
		return $out;
	}

	/** Commission type/value/effective percent for display + ledger sync. */
	public static function commission( $user_id ) {
		$type  = (string) get_user_meta( $user_id, '_sv_commission_type', true );
		$type  = in_array( $type, array( 'default', 'percent', 'fixed' ), true ) ? $type : 'default';
		$value = get_user_meta( $user_id, '_sv_commission_value', true );
		$value = '' === $value || null === $value ? null : (float) $value;
		$default_pct = (float) SV_Replica_Core::settings_get( 'instructor_commission', 50 );
		if ( 'percent' === $type && null !== $value ) {
			$percent = max( 0, min( 100, $value ) );
		} elseif ( 'default' === $type ) {
			$legacy = get_user_meta( $user_id, 'sv_commission_percent', true );
			$percent = '' !== $legacy && null !== $legacy ? max( 0, min( 100, (float) $legacy ) ) : $default_pct;
		} else {
			$percent = $default_pct;
		}
		return array( 'type' => $type, 'value' => $value, 'percent' => $percent, 'default_percent' => $default_pct );
	}

	private static function commission_label( $commission ) {
		if ( 'fixed' === $commission['type'] ) {
			return sprintf( __( 'Fixed %s', 'skillzversity-lms' ), SV_Replica_Core::money( $commission['value'] ?? 0 ) );
		}
		if ( 'percent' === $commission['type'] ) {
			return number_format_i18n( $commission['percent'] ) . '%';
		}
		return number_format_i18n( $commission['percent'] ) . '% (' . __( 'Default', 'skillzversity-lms' ) . ')';
	}

	/** Apply a status change (meta + application + roles + notify). */
	public static function set_status( $user_id, $status ) {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return new WP_Error( 'svr_no_user', __( 'Instructor not found.', 'skillzversity-lms' ) );
		}
		if ( ! in_array( $status, array( 'pending', 'approved', 'blocked' ), true ) ) {
			return new WP_Error( 'svr_bad_status', __( 'Invalid status.', 'skillzversity-lms' ) );
		}
		if ( user_can( $user_id, 'manage_options' ) && 'approved' !== $status ) {
			return new WP_Error( 'svr_admin_block', __( 'Administrators cannot be blocked or set to pending.', 'skillzversity-lms' ) );
		}
		$previous = self::status_of( $user_id );
		update_user_meta( $user_id, '_sv_instructor_status', $status );

		// Sync the latest Phase 2 application.
		$app = self::latest_application( $user_id );
		if ( $app ) {
			global $wpdb;
			$app_status = 'approved' === $status ? 'approved' : ( 'blocked' === $status ? 'rejected' : 'pending' );
			$wpdb->update( SV_DB::table( 'instructor_applications' ), array(
				'status'      => $app_status,
				'reviewed_at' => 'pending' === $app_status ? null : current_time( 'mysql' ),
				'reviewed_by' => get_current_user_id(),
			), array( 'id' => (int) $app->id ) );
		}

		if ( ! get_role( 'sv_instructor' ) ) {
			SV_DB::add_roles_and_caps();
		}
		if ( 'approved' === $status ) {
			$user->add_role( 'sv_instructor' );
			if ( $app ) {
				update_user_meta( $user_id, 'sv_instructor_expertise', $app->expertise );
				update_user_meta( $user_id, 'sv_instructor_bio', $app->bio );
				if ( '' === (string) get_user_meta( $user_id, 'description', true ) ) {
					update_user_meta( $user_id, 'description', $app->bio );
				}
			}
			do_action( 'sv_p2_instructor_approved', (int) $user_id, $app ? (int) $app->id : 0 );
		} else {
			$user->remove_role( 'sv_instructor' );
			$user->remove_role( 'tutor_instructor' );
			$fresh = get_userdata( $user_id );
			if ( $fresh && empty( $fresh->roles ) ) {
				$fresh->add_role( 'subscriber' );
			}
		}
		do_action( 'svr_instructor_status_changed', (int) $user_id, $status, $previous );

		if ( $previous !== $status ) {
			$titles = array(
				'approved' => __( 'Instructor account approved', 'skillzversity-lms' ),
				'blocked'  => __( 'Instructor account blocked', 'skillzversity-lms' ),
				'pending'  => __( 'Instructor account under review', 'skillzversity-lms' ),
			);
			$bodies = array(
				'approved' => __( 'Your instructor account has been approved. You can now create courses and track your earnings.', 'skillzversity-lms' ),
				'blocked'  => __( 'Your instructor account has been blocked. Contact the site team if you believe this is a mistake.', 'skillzversity-lms' ),
				'pending'  => __( 'Your instructor account is pending review. We will let you know once a decision is made.', 'skillzversity-lms' ),
			);
			if ( class_exists( 'SV_Notifications_Center' ) ) {
				SV_Notifications_Center::notify( (int) $user_id, 'instructor_status', $titles[ $status ], $bodies[ $status ], home_url( '/' ) );
			}
			wp_mail( $user->user_email, $titles[ $status ] . ' — ' . get_bloginfo( 'name' ), $bodies[ $status ] );
		}
		return true;
	}

	/** Fixed commission: adjust this order's ledger rows after Phase 2 records them. */
	public static function apply_fixed_commission( $order_id ) {
		global $wpdb;
		$table = SV_DB::table( 'earnings' );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE source = 'woo' AND order_id = %d AND status != 'reversed'", (int) $order_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( (array) $rows as $row ) {
			$commission = self::commission( (int) $row->instructor_id );
			if ( 'fixed' !== $commission['type'] || null === $commission['value'] ) {
				continue;
			}
			$amount     = round( min( (float) $commission['value'], (float) $row->gross_amount ), 2 );
			$fee_amount = 0.0;
			// Mirror Phase 2's platform-fee deduction on the fixed amount.
			if ( class_exists( 'SV_Settings' ) && SV_Settings::bool( 'fees_deduct' ) ) {
				$fee_value  = max( 0, SV_Settings::num( 'fees_amount', 0 ) );
				$fee        = 'percent' === SV_Settings::get( 'fees_type', 'percent' ) ? round( $amount * $fee_value / 100, 2 ) : round( $fee_value, 2 );
				$net        = max( 0, round( $amount - $fee, 2 ) );
				$fee_amount = round( $amount - $net, 2 );
				$amount     = $net;
			}
			$update = array( 'amount' => $amount, 'updated_at' => current_time( 'mysql' ) );
			$has_fee = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", 'fee_amount' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $has_fee ) {
				$update['fee_amount'] = $fee_amount;
			}
			$wpdb->update( $table, $update, array( 'id' => (int) $row->id ) );
		}
	}

	// ---------------------------------------------------------------------
	// Instructors page
	// ---------------------------------------------------------------------

	public static function page_instructors() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		self::handle_bulk();

		$search        = isset( $_GET['search'] ) ? sanitize_text_field( wp_unslash( $_GET['search'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$status_filter = isset( $_GET['status_filter'] ) ? sanitize_key( wp_unslash( $_GET['status_filter'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$course_filter = isset( $_GET['course_filter'] ) ? absint( wp_unslash( $_GET['course_filter'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$reg_from      = isset( $_GET['reg_from'] ) ? sanitize_text_field( wp_unslash( $_GET['reg_from'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$reg_to        = isset( $_GET['reg_to'] ) ? sanitize_text_field( wp_unslash( $_GET['reg_to'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$paged         = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		$ids = self::instructor_ids();
		if ( $course_filter ) {
			$ids = array_values( array_intersect( $ids, self::course_instructor_ids( $course_filter ) ) );
		}
		$users = $ids ? get_users( array( 'include' => $ids, 'orderby' => 'registered', 'order' => 'DESC' ) ) : array();
		$filtered = array();
		$counts   = array( '' => 0, 'pending' => 0, 'approved' => 0, 'blocked' => 0 );
		foreach ( $users as $user ) {
			if ( '' !== $search && false === stripos( $user->display_name, $search ) && false === stripos( $user->user_email, $search ) && false === stripos( $user->user_login, $search ) ) {
				continue;
			}
			if ( $reg_from && $user->user_registered < $reg_from . ' 00:00:00' ) {
				continue;
			}
			if ( $reg_to && $user->user_registered >= gmdate( 'Y-m-d', strtotime( $reg_to . ' +1 day' ) ) . ' 00:00:00' ) {
				continue;
			}
			$status = self::status_of( $user->ID );
			$counts['']++;
			$counts[ $status ]++;
			if ( $status_filter && $status_filter !== $status ) {
				continue;
			}
			$filtered[] = array( 'user' => $user, 'status' => $status );
		}
		$total = count( $filtered );
		$page_rows = array_slice( $filtered, ( $paged - 1 ) * self::PER_PAGE, self::PER_PAGE );
		$page_ids  = array_map( static function ( $r ) { return (int) $r['user']->ID; }, $page_rows );
		$course_counts = self::course_counts( $page_ids );
		$balances      = self::balances( $page_ids );

		SV_Replica_Core::page_open( __( 'Instructors', 'skillzversity-lms' ), '<button type="button" class="sv-rp__btn sv-rp__btn--primary" data-svr-open-modal="svr-instructor-modal" data-svr-instructor-add>' . esc_html__( 'Add New', 'skillzversity-lms' ) . '</button>' );
		if ( isset( $_GET['svr_notice'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$notice = sanitize_key( wp_unslash( $_GET['svr_notice'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$messages = array(
				'bulk_done'  => __( 'Instructor statuses updated.', 'skillzversity-lms' ),
				'bulk_error' => __( 'Some instructors could not be updated (administrators cannot be blocked).', 'skillzversity-lms' ),
			);
			if ( isset( $messages[ $notice ] ) ) {
				echo '<div class="sv-rp__notice sv-rp__notice--' . ( 'bulk_error' === $notice ? 'error' : 'success' ) . '">' . esc_html( $messages[ $notice ] ) . '</div>';
			}
		}

		$course_options = array( '0' => __( 'All Courses', 'skillzversity-lms' ) );
		foreach ( SV_Replica_Reports::scoped_courses() as $c ) {
			$course_options[ (string) $c->ID ] = $c->post_title;
		}
		ob_start();
		SV_Replica_Core::counted_select( 'course_filter', (string) $course_filter, $course_options, __( 'Course', 'skillzversity-lms' ) );
		SV_Replica_Core::counted_select( 'status_filter', $status_filter, array(
			''         => array( __( 'All', 'skillzversity-lms' ), $counts[''] ),
			'pending'  => array( __( 'Pending', 'skillzversity-lms' ), $counts['pending'] ),
			'approved' => array( __( 'Approved', 'skillzversity-lms' ), $counts['approved'] ),
			'blocked'  => array( __( 'Blocked', 'skillzversity-lms' ), $counts['blocked'] ),
		), __( 'Status', 'skillzversity-lms' ) );
		SV_Replica_Core::date_field( 'reg_from', $reg_from, __( 'Registered from', 'skillzversity-lms' ) );
		SV_Replica_Core::date_field( 'reg_to', $reg_to, __( 'Registered to', 'skillzversity-lms' ) );
		$filters_html = ob_get_clean();

		echo '<form method="get">';
		echo '<input type="hidden" name="page" value="sv-instructors">';
		wp_nonce_field( 'sv_replica_bulk' );
		SV_Replica_Core::toolbar( array(
			'bulk'               => array(
				'approve' => __( 'Approve', 'skillzversity-lms' ),
				'pending' => __( 'Pending', 'skillzversity-lms' ),
				'block'   => __( 'Block', 'skillzversity-lms' ),
			),
			'search'             => $search,
			'search_placeholder' => __( 'Search instructors…', 'skillzversity-lms' ),
			'filters_html'       => $filters_html,
			'has_filters'        => $course_filter || $status_filter || $reg_from || $reg_to,
		) );

		if ( ! $page_rows ) {
			SV_Replica_Core::empty_state();
			echo '</form>';
			self::instructor_modal();
			SV_Replica_Core::page_close();
			return;
		}
		SV_Replica_Core::table_open( array(
			'instructor' => array( __( 'Instructor', 'skillzversity-lms' ), false ),
			'email'      => array( __( 'Email', 'skillzversity-lms' ), false ),
			'courses'    => array( __( 'Courses', 'skillzversity-lms' ), false ),
			'summary'    => array( __( 'Account Summary', 'skillzversity-lms' ), false ),
			'commission' => array( __( 'Commission', 'skillzversity-lms' ), false ),
			'status'     => array( __( 'Status', 'skillzversity-lms' ), false ),
			'action'     => array( __( 'Action', 'skillzversity-lms' ), false ),
		), '', 'desc', true );
		foreach ( $page_rows as $row ) {
			$user = $row['user'];
			$uid  = (int) $user->ID;
			$bal  = $balances[ $uid ];
			echo '<tr>';
			echo '<td class="sv-rp__col-check"><input type="checkbox" name="svr_ids[]" value="' . $uid . '"></td>';
			echo '<td><span class="sv-rp__person">' . SV_Replica_Core::avatar( $user, 36 ) . '<span class="sv-rp__person-name">' . esc_html( $user->display_name ) . '<br><a class="sv-rp__muted" href="' . esc_url( get_author_posts_url( $uid ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'View profile', 'skillzversity-lms' ) . '</a></span></span></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<td>' . esc_html( $user->user_email ) . '</td>';
			echo '<td>' . esc_html( number_format_i18n( $course_counts[ $uid ] ?? 0 ) ) . '</td>';
			echo '<td><span class="svr-account-summary">';
			echo '<span>' . esc_html__( 'Earnings', 'skillzversity-lms' ) . ': <strong>' . esc_html( SV_Replica_Core::money( $bal['earnings'] ) ) . '</strong></span>';
			echo '<span>' . esc_html__( 'Withdrawal', 'skillzversity-lms' ) . ': <strong>' . esc_html( SV_Replica_Core::money( $bal['withdrawal'] ) ) . '</strong></span>';
			echo '<span>' . esc_html__( 'Balance', 'skillzversity-lms' ) . ': <strong>' . esc_html( SV_Replica_Core::money( $bal['balance'] ) ) . '</strong></span>';
			echo '</span></td>';
			echo '<td>' . esc_html( self::commission_label( self::commission( $uid ) ) ) . '</td>';
			echo '<td>';
			SV_Replica_Core::status_dropdown( 'svr_instructor_status', $uid, $row['status'], array(
				'pending'  => __( 'Pending', 'skillzversity-lms' ),
				'approved' => __( 'Approved', 'skillzversity-lms' ),
				'blocked'  => __( 'Blocked', 'skillzversity-lms' ),
			) );
			echo '</td>';
			echo '<td><button type="button" class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" data-svr-instructor-edit data-id="' . $uid . '">' . esc_html__( 'Edit', 'skillzversity-lms' ) . '</button></td>';
			echo '</tr>';
		}
		SV_Replica_Core::table_close();
		echo '</form>';
		SV_Replica_Core::pagination( $total, self::PER_PAGE, $paged );
		self::instructor_modal();
		SV_Replica_Core::page_close();
	}

	private static function handle_bulk() {
		if ( ! isset( $_GET['svr_bulk_action'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		if ( ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'sv_replica_bulk' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$action = sanitize_key( wp_unslash( $_GET['svr_bulk_action'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$map    = array( 'approve' => 'approved', 'pending' => 'pending', 'block' => 'blocked' );
		if ( ! isset( $map[ $action ] ) ) {
			return;
		}
		$ids    = isset( $_GET['svr_ids'] ) ? array_map( 'absint', (array) wp_unslash( $_GET['svr_ids'] ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$errors = 0;
		foreach ( $ids as $id ) {
			$result = self::set_status( $id, $map[ $action ] );
			if ( is_wp_error( $result ) ) {
				$errors++;
			}
		}
		$args = array( 'page' => 'sv-instructors', 'svr_notice' => $errors ? 'bulk_error' : 'bulk_done' );
		foreach ( array( 'search', 'status_filter', 'course_filter', 'reg_from', 'reg_to', 'paged' ) as $key ) {
			if ( isset( $_GET[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$args[ $key ] = sanitize_text_field( wp_unslash( $_GET[ $key ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			}
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	private static function instructor_modal() {
		$default_pct = (float) SV_Replica_Core::settings_get( 'instructor_commission', 50 );
		?>
		<div class="sv-rp__modal-backdrop" id="svr-instructor-modal" hidden>
			<div class="sv-rp__modal sv-rp__modal--lg" role="dialog" aria-modal="true" aria-labelledby="svr-instructor-title">
				<h3 id="svr-instructor-title"><?php esc_html_e( 'Add New Instructor', 'skillzversity-lms' ); ?></h3>
				<input type="hidden" id="svr-inst-id" value="">
				<div class="sv-rp__grid sv-rp__grid--even">
					<div>
						<?php SV_Replica_Core::field_row( __( 'First Name', 'skillzversity-lms' ), '', '<input type="text" class="sv-rp__input" id="svr-inst-first-name" data-field="first_name">' ); ?>
						<?php SV_Replica_Core::field_row( __( 'Username', 'skillzversity-lms' ), '', '<input type="text" class="sv-rp__input" id="svr-inst-username" data-field="username">' ); ?>
						<?php SV_Replica_Core::field_row( __( 'Phone', 'skillzversity-lms' ), '', '<input type="tel" class="sv-rp__input" id="svr-inst-phone" data-field="phone">' ); ?>
					</div>
					<div>
						<?php SV_Replica_Core::field_row( __( 'Last Name', 'skillzversity-lms' ), '', '<input type="text" class="sv-rp__input" id="svr-inst-last-name" data-field="last_name">' ); ?>
						<?php SV_Replica_Core::field_row( __( 'Email', 'skillzversity-lms' ), '', '<input type="email" class="sv-rp__input" id="svr-inst-email" data-field="email">' ); ?>
						<?php SV_Replica_Core::field_row( __( 'Job Title', 'skillzversity-lms' ), '', '<input type="text" class="sv-rp__input" id="svr-inst-job-title" data-field="job_title" placeholder="' . esc_attr__( 'e.g. Senior Data Analyst', 'skillzversity-lms' ) . '">' ); ?>
					</div>
				</div>
				<div data-svr-create-only>
					<div class="sv-rp__grid sv-rp__grid--even">
						<div><?php SV_Replica_Core::field_row( __( 'Password', 'skillzversity-lms' ), '', '<input type="password" class="sv-rp__input" id="svr-inst-password" data-field="password" autocomplete="new-password">' ); ?></div>
						<div><?php SV_Replica_Core::field_row( __( 'Confirm Password', 'skillzversity-lms' ), '', '<input type="password" class="sv-rp__input" id="svr-inst-password-confirm" data-field="password_confirm" autocomplete="new-password">' ); ?></div>
					</div>
					<?php SV_Replica_Core::field_row( __( 'Status', 'skillzversity-lms' ), '', '<select class="sv-rp__select" id="svr-inst-status"><option value="approved">' . esc_html__( 'Approved', 'skillzversity-lms' ) . '</option><option value="pending">' . esc_html__( 'Pending', 'skillzversity-lms' ) . '</option><option value="blocked">' . esc_html__( 'Blocked', 'skillzversity-lms' ) . '</option></select>' ); ?>
					<label class="sv-rp__check"><input type="checkbox" id="svr-inst-send-email" checked> <?php esc_html_e( 'Send welcome email', 'skillzversity-lms' ); ?></label>
				</div>
				<?php
				$commission_control = '<select class="sv-rp__select" id="svr-inst-commission-type">'
					. '<option value="default">' . esc_html( sprintf( __( 'Default (%s%%)', 'skillzversity-lms' ), number_format_i18n( $default_pct ) ) ) . '</option>'
					. '<option value="percent">' . esc_html__( 'Percent', 'skillzversity-lms' ) . '</option>'
					. '<option value="fixed">' . esc_html__( 'Fixed', 'skillzversity-lms' ) . '</option>'
					. '</select> <input type="number" class="sv-rp__input svr-commission-value" id="svr-inst-commission-value" data-field="commission_value" min="0" step="0.01" placeholder="50">';
				SV_Replica_Core::field_row( __( 'Commission', 'skillzversity-lms' ), __( 'Percent of each sale, or a fixed amount per course sale.', 'skillzversity-lms' ), $commission_control );
				?>
				<div class="sv-rp__field">
					<span class="sv-rp__row-label-text"><?php esc_html_e( 'Bio', 'skillzversity-lms' ); ?></span>
					<?php wp_editor( '', 'svr-inst-bio', array( 'media_buttons' => false, 'textarea_rows' => 5, 'teeny' => true ) ); ?>
				</div>
				<div class="sv-rp__grid sv-rp__grid--even">
					<div class="sv-rp__field">
						<span class="sv-rp__row-label-text"><?php esc_html_e( 'Profile Photo', 'skillzversity-lms' ); ?></span>
						<div class="svr-media-field"><img id="svr-inst-photo-preview" class="svr-media-preview" alt="" hidden>
						<input type="hidden" id="svr-inst-photo-id" value=""><input type="hidden" id="svr-inst-photo-url" value="">
						<button type="button" class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" data-svr-media="photo"><?php esc_html_e( 'Upload Photo', 'skillzversity-lms' ); ?></button>
						<button type="button" class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" data-svr-media-clear="photo"><?php esc_html_e( 'Remove', 'skillzversity-lms' ); ?></button></div>
					</div>
					<div class="sv-rp__field">
						<span class="sv-rp__row-label-text"><?php esc_html_e( 'Cover Photo', 'skillzversity-lms' ); ?></span>
						<div class="svr-media-field"><img id="svr-inst-cover-preview" class="svr-media-preview" alt="" hidden>
						<input type="hidden" id="svr-inst-cover-id" value=""><input type="hidden" id="svr-inst-cover-url" value="">
						<button type="button" class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" data-svr-media="cover"><?php esc_html_e( 'Upload Cover', 'skillzversity-lms' ); ?></button>
						<button type="button" class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" data-svr-media-clear="cover"><?php esc_html_e( 'Remove', 'skillzversity-lms' ); ?></button></div>
					</div>
				</div>
				<p class="sv-rp__error" id="svr-inst-error" hidden></p>
				<div class="sv-rp__modal-actions">
					<button type="button" class="sv-rp__btn sv-rp__btn--outline" data-svr-close-modal><?php esc_html_e( 'Cancel', 'skillzversity-lms' ); ?></button>
					<button type="button" class="sv-rp__btn sv-rp__btn--primary" id="svr-inst-save"><?php esc_html_e( 'Create Instructor', 'skillzversity-lms' ); ?></button>
				</div>
			</div>
		</div>
		<?php
	}

	// ---------------------------------------------------------------------
	// Instructor AJAX
	// ---------------------------------------------------------------------

	private static function instructor_payload( $user ) {
		$uid        = (int) $user->ID;
		$commission = self::commission( $uid );
		$bio        = (string) get_user_meta( $uid, 'sv_instructor_bio', true );
		if ( '' === $bio ) {
			$bio = (string) get_user_meta( $uid, 'description', true );
		}
		$phone = (string) get_user_meta( $uid, '_sv_phone', true );
		if ( '' === $phone ) {
			$phone = (string) get_user_meta( $uid, 'billing_phone', true );
		}
		return array(
			'id'               => $uid,
			'first_name'       => (string) get_user_meta( $uid, 'first_name', true ),
			'last_name'        => (string) get_user_meta( $uid, 'last_name', true ),
			'username'         => $user->user_login,
			'email'            => $user->user_email,
			'phone'            => $phone,
			'job_title'        => (string) get_user_meta( $uid, 'sv_instructor_title', true ),
			'commission_type'  => $commission['type'],
			'commission_value' => null === $commission['value'] ? '' : $commission['value'],
			'bio'              => $bio,
			'photo_id'         => (int) get_user_meta( $uid, '_sv_photo_id', true ),
			'photo_url'        => (string) get_user_meta( $uid, 'sv_avatar_url', true ),
			'cover_id'         => (int) get_user_meta( $uid, '_sv_cover_id', true ),
			'cover_url'        => (string) get_user_meta( $uid, '_sv_cover_url', true ),
			'status'           => self::status_of( $uid ),
		);
	}

	public static function ajax_get() {
		SV_Replica_Core::check_ajax( 'manage_options' );
		$id   = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$user = get_userdata( $id );
		if ( ! $user ) {
			SV_Replica_Core::json_err( __( 'Instructor not found.', 'skillzversity-lms' ), 404 );
		}
		SV_Replica_Core::json_ok( array( 'instructor' => self::instructor_payload( $user ) ) );
	}

	/** Shared field validation. Returns [data, errors]. */
	private static function validate_fields( $creating, $user_id = 0 ) {
		$get = static function ( $key ) {
			return isset( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		};
		$data = array(
			'first_name'       => sanitize_text_field( $get( 'first_name' ) ),
			'last_name'        => sanitize_text_field( $get( 'last_name' ) ),
			'username'         => sanitize_user( $get( 'username' ), true ),
			'email'            => sanitize_email( $get( 'email' ) ),
			'phone'            => sanitize_text_field( $get( 'phone' ) ),
			'job_title'        => sanitize_text_field( $get( 'job_title' ) ),
			'commission_type'  => sanitize_key( $get( 'commission_type' ) ),
			'commission_value' => $get( 'commission_value' ),
			'bio'              => wp_kses_post( $get( 'bio' ) ),
			'photo_id'         => absint( $get( 'photo_id' ) ),
			'photo_url'        => esc_url_raw( $get( 'photo_url' ) ),
			'cover_id'         => absint( $get( 'cover_id' ) ),
			'cover_url'        => esc_url_raw( $get( 'cover_url' ) ),
			'password'         => (string) $get( 'password' ),
			'password_confirm' => (string) $get( 'password_confirm' ),
			'status'           => sanitize_key( $get( 'status' ) ),
			'send_email'       => '1' === (string) $get( 'send_email' ),
		);
		$errors = array();
		if ( '' === $data['first_name'] ) {
			$errors['first_name'] = __( 'First name is required.', 'skillzversity-lms' );
		}
		if ( ! is_email( $data['email'] ) ) {
			$errors['email'] = __( 'Enter a valid email address.', 'skillzversity-lms' );
		} else {
			$existing = email_exists( $data['email'] );
			if ( $existing && (int) $existing !== (int) $user_id ) {
				$errors['email'] = __( 'That email is already in use.', 'skillzversity-lms' );
			}
		}
		if ( $creating ) {
			if ( '' === $data['username'] ) {
				$errors['username'] = __( 'Username is required.', 'skillzversity-lms' );
			} elseif ( username_exists( $data['username'] ) ) {
				$errors['username'] = __( 'That username is already taken.', 'skillzversity-lms' );
			}
			if ( strlen( $data['password'] ) < 8 ) {
				$errors['password'] = __( 'Password must be at least 8 characters.', 'skillzversity-lms' );
			} elseif ( $data['password'] !== $data['password_confirm'] ) {
				$errors['password_confirm'] = __( 'Passwords do not match.', 'skillzversity-lms' );
			}
		}
		if ( ! in_array( $data['commission_type'], array( 'default', 'percent', 'fixed' ), true ) ) {
			$data['commission_type'] = 'default';
		}
		if ( 'percent' === $data['commission_type'] ) {
			if ( '' === $data['commission_value'] || ! is_numeric( $data['commission_value'] ) || (float) $data['commission_value'] < 0 || (float) $data['commission_value'] > 100 ) {
				$errors['commission_value'] = __( 'Enter a commission percent between 0 and 100.', 'skillzversity-lms' );
			}
		} elseif ( 'fixed' === $data['commission_type'] ) {
			if ( '' === $data['commission_value'] || ! is_numeric( $data['commission_value'] ) || (float) $data['commission_value'] < 0 ) {
				$errors['commission_value'] = __( 'Enter a fixed commission amount (0 or more).', 'skillzversity-lms' );
			}
		}
		return array( $data, $errors );
	}

	private static function save_meta( $user_id, $data ) {
		update_user_meta( $user_id, '_sv_phone', $data['phone'] );
		update_user_meta( $user_id, 'sv_instructor_title', $data['job_title'] );
		update_user_meta( $user_id, 'sv_instructor_bio', $data['bio'] );
		update_user_meta( $user_id, 'description', wp_strip_all_tags( $data['bio'] ) );
		update_user_meta( $user_id, '_sv_commission_type', $data['commission_type'] );
		if ( 'default' === $data['commission_type'] ) {
			delete_user_meta( $user_id, '_sv_commission_value' );
			delete_user_meta( $user_id, 'sv_commission_percent' );
		} else {
			update_user_meta( $user_id, '_sv_commission_value', (float) $data['commission_value'] );
			if ( 'percent' === $data['commission_type'] ) {
				// Keep the Phase 2 ledger meta in sync.
				update_user_meta( $user_id, 'sv_commission_percent', max( 0, min( 100, (float) $data['commission_value'] ) ) );
			}
		}
		$photo_url = $data['photo_id'] ? ( wp_get_attachment_url( $data['photo_id'] ) ?: $data['photo_url'] ) : $data['photo_url'];
		$cover_url = $data['cover_id'] ? ( wp_get_attachment_url( $data['cover_id'] ) ?: $data['cover_url'] ) : $data['cover_url'];
		update_user_meta( $user_id, '_sv_photo_id', $data['photo_id'] );
		update_user_meta( $user_id, 'sv_avatar_url', $photo_url );
		update_user_meta( $user_id, '_sv_cover_id', $data['cover_id'] );
		update_user_meta( $user_id, '_sv_cover_url', $cover_url );
	}

	private static function field_errors( $errors ) {
		wp_send_json_error( array(
			'message' => __( 'Please fix the highlighted fields.', 'skillzversity-lms' ),
			'errors'  => $errors,
		), 400 );
	}

	public static function ajax_save() {
		SV_Replica_Core::check_ajax( 'manage_options' );
		$id   = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$user = get_userdata( $id );
		if ( ! $user ) {
			SV_Replica_Core::json_err( __( 'Instructor not found.', 'skillzversity-lms' ), 404 );
		}
		list( $data, $errors ) = self::validate_fields( false, $id );
		if ( $errors ) {
			self::field_errors( $errors );
		}
		$result = wp_update_user( array(
			'ID'           => $id,
			'first_name'   => $data['first_name'],
			'last_name'    => $data['last_name'],
			'display_name' => trim( $data['first_name'] . ' ' . $data['last_name'] ),
			'user_email'   => $data['email'],
		) );
		if ( is_wp_error( $result ) ) {
			SV_Replica_Core::json_err( $result->get_error_message() );
		}
		self::save_meta( $id, $data );
		SV_Replica_Core::json_ok( array( 'reload' => true ), __( 'Instructor updated.', 'skillzversity-lms' ) );
	}

	public static function ajax_create() {
		SV_Replica_Core::check_ajax( 'manage_options' );
		list( $data, $errors ) = self::validate_fields( true );
		if ( $errors ) {
			self::field_errors( $errors );
		}
		$user_id = wp_insert_user( array(
			'user_login'   => $data['username'],
			'user_email'   => $data['email'],
			'user_pass'    => $data['password'],
			'first_name'   => $data['first_name'],
			'last_name'    => $data['last_name'],
			'display_name' => trim( $data['first_name'] . ' ' . $data['last_name'] ),
			'role'         => 'subscriber',
		) );
		if ( is_wp_error( $user_id ) ) {
			SV_Replica_Core::json_err( $user_id->get_error_message() );
		}
		self::save_meta( $user_id, $data );
		$status = in_array( $data['status'], array( 'pending', 'approved', 'blocked' ), true ) ? $data['status'] : 'approved';
		$result = self::set_status( $user_id, $status );
		if ( is_wp_error( $result ) ) {
			SV_Replica_Core::json_err( $result->get_error_message() );
		}
		if ( $data['send_email'] ) {
			// Sends the standard "account created / set your password" mail.
			wp_new_user_notification( $user_id, null, 'user' );
		}
		SV_Replica_Core::json_ok( array( 'reload' => true, 'id' => (int) $user_id ), __( 'Instructor created.', 'skillzversity-lms' ) );
	}

	public static function ajax_status() {
		SV_Replica_Core::check_ajax( 'manage_options' );
		$id     = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$status = isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$result = self::set_status( $id, $status );
		if ( is_wp_error( $result ) ) {
			SV_Replica_Core::json_err( $result->get_error_message() );
		}
		$labels = array( 'approved' => __( 'Instructor approved.', 'skillzversity-lms' ), 'pending' => __( 'Instructor set to pending.', 'skillzversity-lms' ), 'blocked' => __( 'Instructor blocked.', 'skillzversity-lms' ) );
		SV_Replica_Core::json_ok( array( 'reload' => true ), $labels[ $status ] ?? __( 'Status updated.', 'skillzversity-lms' ) );
	}

	// ---------------------------------------------------------------------
	// Withdraw Requests page
	// ---------------------------------------------------------------------

	public static function page_withdrawals() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		global $wpdb;
		$table         = SV_DB::table( 'withdrawals' );
		$status_filter = isset( $_GET['status_filter'] ) ? sanitize_key( wp_unslash( $_GET['status_filter'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$from          = isset( $_GET['from'] ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$to            = isset( $_GET['to'] ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$search        = isset( $_GET['search'] ) ? sanitize_text_field( wp_unslash( $_GET['search'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$paged         = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		$counts = array( '' => 0, 'pending' => 0, 'approved' => 0, 'paid' => 0, 'rejected' => 0 );
		foreach ( (array) $wpdb->get_results( "SELECT status, COUNT(*) AS cnt FROM {$table} GROUP BY status" ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$counts[''] += (int) $r->cnt;
			if ( isset( $counts[ $r->status ] ) ) {
				$counts[ $r->status ] = (int) $r->cnt;
			}
		}
		$pending_total = (float) $wpdb->get_var( "SELECT COALESCE(SUM(amount),0) FROM {$table} WHERE status = 'pending'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$approved_total = (float) $wpdb->get_var( "SELECT COALESCE(SUM(amount),0) FROM {$table} WHERE status = 'approved'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$paid_total = (float) $wpdb->get_var( "SELECT COALESCE(SUM(amount),0) FROM {$table} WHERE status = 'paid'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$where = '1=1';
		if ( in_array( $status_filter, array( 'pending', 'approved', 'paid', 'rejected' ), true ) ) {
			$where .= $wpdb->prepare( ' AND w.status = %s', $status_filter ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		if ( $from ) {
			$where .= $wpdb->prepare( ' AND w.requested_at >= %s', $from . ' 00:00:00' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		if ( $to ) {
			$where .= $wpdb->prepare( ' AND w.requested_at < %s', gmdate( 'Y-m-d', strtotime( $to . ' +1 day' ) ) . ' 00:00:00' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		if ( '' !== $search ) {
			$where .= $wpdb->prepare( ' AND (u.display_name LIKE %s OR u.user_email LIKE %s)', '%' . $wpdb->esc_like( $search ) . '%', '%' . $wpdb->esc_like( $search ) . '%' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} w JOIN {$wpdb->users} u ON u.ID = w.instructor_id WHERE {$where}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows  = $wpdb->get_results( "SELECT w.* FROM {$table} w JOIN {$wpdb->users} u ON u.ID = w.instructor_id WHERE {$where} ORDER BY w.requested_at DESC LIMIT " . self::PER_PAGE . ' OFFSET ' . ( ( $paged - 1 ) * self::PER_PAGE ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$users = SV_Replica_Reports::users_map( array_map( static function ( $r ) { return (int) $r->instructor_id; }, (array) $rows ) );

		SV_Replica_Core::page_open( __( 'Withdraw Requests', 'skillzversity-lms' ) );
		echo '<div class="sv-rp__stats">';
		$cards = array(
			__( 'Pending', 'skillzversity-lms' )              => SV_Replica_Core::money( $pending_total ) . ' (' . number_format_i18n( $counts['pending'] ) . ')',
			__( 'Approved (awaiting payout)', 'skillzversity-lms' ) => SV_Replica_Core::money( $approved_total ) . ' (' . number_format_i18n( $counts['approved'] ) . ')',
			__( 'Paid Out', 'skillzversity-lms' )             => SV_Replica_Core::money( $paid_total ),
		);
		foreach ( $cards as $label => $value ) {
			echo '<div class="sv-rp__stat"><div class="sv-rp__stat-label">' . esc_html( $label ) . '</div><div class="sv-rp__stat-value">' . esc_html( $value ) . '</div></div>';
		}
		echo '</div>';

		ob_start();
		SV_Replica_Core::counted_select( 'status_filter', $status_filter, array(
			''         => array( __( 'All', 'skillzversity-lms' ), $counts[''] ),
			'pending'  => array( __( 'Pending', 'skillzversity-lms' ), $counts['pending'] ),
			'approved' => array( __( 'Approved', 'skillzversity-lms' ), $counts['approved'] ),
			'paid'     => array( __( 'Paid', 'skillzversity-lms' ), $counts['paid'] ),
			'rejected' => array( __( 'Rejected', 'skillzversity-lms' ), $counts['rejected'] ),
		), __( 'Status', 'skillzversity-lms' ) );
		SV_Replica_Core::date_field( 'from', $from, __( 'Requested from', 'skillzversity-lms' ) );
		SV_Replica_Core::date_field( 'to', $to, __( 'Requested to', 'skillzversity-lms' ) );
		$filters_html = ob_get_clean();

		echo '<form method="get">';
		echo '<input type="hidden" name="page" value="sv-withdrawals">';
		SV_Replica_Core::toolbar( array(
			'search'             => $search,
			'search_placeholder' => __( 'Search instructors…', 'skillzversity-lms' ),
			'filters_html'       => $filters_html,
			'has_filters'        => $status_filter || $from || $to,
		) );
		echo '</form>';

		if ( ! $rows ) {
			SV_Replica_Core::empty_state();
			self::withdraw_modals();
			SV_Replica_Core::page_close();
			return;
		}
		SV_Replica_Core::table_open( array(
			'instructor' => array( __( 'Instructor', 'skillzversity-lms' ), false ),
			'amount'     => array( __( 'Amount', 'skillzversity-lms' ), false ),
			'method'     => array( __( 'Method', 'skillzversity-lms' ), false ),
			'details'    => array( __( 'Details', 'skillzversity-lms' ), false ),
			'date'       => array( __( 'Date', 'skillzversity-lms' ), false ),
			'status'     => array( __( 'Status', 'skillzversity-lms' ), false ),
			'action'     => array( __( 'Action', 'skillzversity-lms' ), false ),
		), '', 'desc', false );
		foreach ( $rows as $row ) {
			$user = $users[ (int) $row->instructor_id ] ?? null;
			echo '<tr>';
			echo '<td><span class="sv-rp__person">' . SV_Replica_Core::avatar( $user, 32 ) . '<span class="sv-rp__person-name">' . esc_html( $user ? $user->display_name : '—' ) . '</span></span></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<td>' . esc_html( SV_Replica_Core::money( $row->amount ) ) . '</td>';
			echo '<td>' . esc_html( self::method_label( (string) $row->method ) ) . '</td>';
			echo '<td><span class="svr-masked">••••</span> <button type="button" class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" data-svr-withdraw-view data-id="' . (int) $row->id . '">' . esc_html__( 'View', 'skillzversity-lms' ) . '</button></td>';
			echo '<td>' . esc_html( SV_Replica_Core::date_fmt( $row->requested_at ) ) . '</td>';
			echo '<td>' . SV_Replica_Core::status_badge( $row->status ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<td>';
			if ( 'pending' === $row->status ) {
				echo '<button type="button" class="sv-rp__btn sv-rp__btn--primary sv-rp__btn--sm" data-svr-withdraw-act="approve" data-id="' . (int) $row->id . '">' . esc_html__( 'Approve', 'skillzversity-lms' ) . '</button> ';
				echo '<button type="button" class="sv-rp__btn sv-rp__btn--danger sv-rp__btn--sm" data-svr-withdraw-act="reject" data-id="' . (int) $row->id . '">' . esc_html__( 'Reject', 'skillzversity-lms' ) . '</button>';
			} elseif ( 'approved' === $row->status ) {
				echo '<button type="button" class="sv-rp__btn sv-rp__btn--primary sv-rp__btn--sm" data-svr-withdraw-act="paid" data-id="' . (int) $row->id . '">' . esc_html__( 'Mark Paid', 'skillzversity-lms' ) . '</button>';
			} else {
				echo '<span class="sv-rp__muted">—</span>';
			}
			echo '</td>';
			echo '</tr>';
		}
		SV_Replica_Core::table_close();
		SV_Replica_Core::pagination( $total, self::PER_PAGE, $paged );
		self::withdraw_modals();
		SV_Replica_Core::page_close();
	}

	private static function method_label( $method ) {
		if ( class_exists( 'SV_P2_Instructors' ) && '' !== $method ) {
			return SV_P2_Instructors::withdraw_method_label( $method );
		}
		return '' !== $method ? ucwords( str_replace( '_', ' ', $method ) ) : __( 'Bank Transfer', 'skillzversity-lms' );
	}

	private static function withdraw_modals() {
		?>
		<div class="sv-rp__modal-backdrop" id="svr-withdraw-details-modal" hidden>
			<div class="sv-rp__modal sv-rp__modal--sm" role="dialog" aria-modal="true" aria-labelledby="svr-withdraw-details-title">
				<h3 id="svr-withdraw-details-title"><?php esc_html_e( 'Payout Details', 'skillzversity-lms' ); ?></h3>
				<div id="svr-withdraw-details-body"><p class="sv-rp__muted"><?php esc_html_e( 'Loading…', 'skillzversity-lms' ); ?></p></div>
				<div class="sv-rp__modal-actions">
					<button type="button" class="sv-rp__btn sv-rp__btn--outline" data-svr-close-modal><?php esc_html_e( 'Close', 'skillzversity-lms' ); ?></button>
				</div>
			</div>
		</div>
		<div class="sv-rp__modal-backdrop" id="svr-withdraw-action-modal" hidden>
			<div class="sv-rp__modal sv-rp__modal--sm" role="dialog" aria-modal="true" aria-labelledby="svr-withdraw-action-title">
				<h3 id="svr-withdraw-action-title"><?php esc_html_e( 'Approve withdrawal', 'skillzversity-lms' ); ?></h3>
				<p id="svr-withdraw-action-body" class="sv-rp__muted"></p>
				<input type="hidden" id="svr-withdraw-id" value="">
				<input type="hidden" id="svr-withdraw-action" value="">
				<?php
				SV_Replica_Core::field_row( __( 'Reference', 'skillzversity-lms' ), __( 'Optional payment reference.', 'skillzversity-lms' ), '<input type="text" class="sv-rp__input" id="svr-withdraw-reference">' );
				SV_Replica_Core::field_row( __( 'Note', 'skillzversity-lms' ), __( 'Optional note kept with the request.', 'skillzversity-lms' ), '<textarea class="sv-rp__input" id="svr-withdraw-note" rows="3"></textarea>' );
				?>
				<p class="sv-rp__error" id="svr-withdraw-error" hidden></p>
				<div class="sv-rp__modal-actions">
					<button type="button" class="sv-rp__btn sv-rp__btn--outline" data-svr-close-modal><?php esc_html_e( 'Cancel', 'skillzversity-lms' ); ?></button>
					<button type="button" class="sv-rp__btn sv-rp__btn--primary" id="svr-withdraw-confirm"><?php esc_html_e( 'Confirm', 'skillzversity-lms' ); ?></button>
				</div>
			</div>
		</div>
		<?php
	}

	/** Payout details for an instructor+method (new meta, then legacy Tutor meta). */
	private static function payout_details( $user_id, $method ) {
		$details = array();
		$new = get_user_meta( $user_id, '_sv_payout_details', true );
		if ( is_array( $new ) ) {
			$scoped = isset( $new[ $method ] ) && is_array( $new[ $method ] ) ? $new[ $method ] : $new;
			foreach ( $scoped as $label => $value ) {
				if ( is_scalar( $value ) && '' !== (string) $value ) {
					$details[] = array( 'label' => (string) $label, 'value' => (string) $value );
				}
			}
		}
		if ( $details ) {
			return $details;
		}
		$keys = array(
			'bank'   => 'bank_transfer_withdraw',
			'paypal' => 'paypal_withdraw',
			'echeck' => 'echeck_withdraw',
		);
		$candidates = array();
		if ( isset( $keys[ $method ] ) ) {
			$candidates[] = get_user_meta( $user_id, '_tutor_withdraw_method_data_' . $keys[ $method ], true );
		}
		$candidates[] = get_user_meta( $user_id, '_tutor_withdraw_method_data', true );
		foreach ( $candidates as $data ) {
			if ( ! is_array( $data ) ) {
				continue;
			}
			foreach ( $data as $key => $field ) {
				if ( in_array( $key, array( 'withdraw_method_key', 'withdraw_method_name' ), true ) ) {
					continue;
				}
				if ( is_array( $field ) && isset( $field['value'] ) && '' !== (string) $field['value'] ) {
					$details[] = array( 'label' => (string) ( $field['label'] ?? ucwords( str_replace( '_', ' ', $key ) ) ), 'value' => (string) $field['value'] );
				} elseif ( is_scalar( $field ) && '' !== (string) $field ) {
					$details[] = array( 'label' => ucwords( str_replace( '_', ' ', $key ) ), 'value' => (string) $field );
				}
			}
			if ( $details ) {
				break;
			}
		}
		return $details;
	}

	public static function ajax_withdraw_details() {
		SV_Replica_Core::check_ajax( 'manage_options' );
		$id = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		global $wpdb;
		$table = SV_DB::table( 'withdrawals' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $row ) {
			SV_Replica_Core::json_err( __( 'Withdrawal not found.', 'skillzversity-lms' ), 404 );
		}
		$user       = get_userdata( (int) $row->instructor_id );
		$method     = '' !== (string) $row->method ? (string) $row->method : 'bank';
		$details    = self::payout_details( (int) $row->instructor_id, $method );
		$processed_by = (int) $row->processed_by ? get_userdata( (int) $row->processed_by ) : null;
		$fields = array(
			array( 'label' => __( 'Instructor', 'skillzversity-lms' ), 'value' => $user ? $user->display_name . ' (' . $user->user_email . ')' : '—' ),
			array( 'label' => __( 'Amount', 'skillzversity-lms' ), 'value' => SV_Replica_Core::money( $row->amount ) ),
			array( 'label' => __( 'Method', 'skillzversity-lms' ), 'value' => self::method_label( $method ) ),
			array( 'label' => __( 'Status', 'skillzversity-lms' ), 'value' => ucfirst( $row->status ) ),
			array( 'label' => __( 'Requested', 'skillzversity-lms' ), 'value' => SV_Replica_Core::date_fmt( $row->requested_at ) ),
		);
		if ( $row->processed_at ) {
			$fields[] = array( 'label' => __( 'Processed', 'skillzversity-lms' ), 'value' => SV_Replica_Core::date_fmt( $row->processed_at ) . ( $processed_by ? ' · ' . $processed_by->display_name : '' ) );
		}
		if ( '' !== (string) $row->reference ) {
			$fields[] = array( 'label' => __( 'Reference', 'skillzversity-lms' ), 'value' => (string) $row->reference );
		}
		if ( '' !== (string) $row->admin_note ) {
			$fields[] = array( 'label' => __( 'Admin note', 'skillzversity-lms' ), 'value' => (string) $row->admin_note );
		}
		SV_Replica_Core::json_ok( array(
			'fields'        => $fields,
			'payout'        => $details,
			'payout_empty'  => __( 'No payout details on file. Ask the instructor to add their payout details, or contact them by email.', 'skillzversity-lms' ),
		) );
	}

	public static function ajax_withdraw_action() {
		SV_Replica_Core::check_ajax( 'manage_options' );
		$id        = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$action    = isset( $_POST['action'] ) ? sanitize_key( wp_unslash( $_POST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$reference = isset( $_POST['reference'] ) ? sanitize_text_field( wp_unslash( $_POST['reference'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$note      = isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! in_array( $action, array( 'approve', 'reject', 'paid' ), true ) ) {
			SV_Replica_Core::json_err( __( 'Unknown action.', 'skillzversity-lms' ) );
		}
		global $wpdb;
		$table = SV_DB::table( 'withdrawals' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $row ) {
			SV_Replica_Core::json_err( __( 'Withdrawal not found.', 'skillzversity-lms' ), 404 );
		}
		// Preserve an existing reference when the admin leaves it blank.
		if ( '' === $reference ) {
			$reference = (string) $row->reference;
		}
		$result = SV_P2_Instructors::process_withdrawal( $id, $action, $reference, $note );
		if ( is_wp_error( $result ) ) {
			SV_Replica_Core::json_err( $result->get_error_message() );
		}
		$status_map = array( 'approve' => 'approved', 'reject' => 'rejected', 'paid' => 'paid' );
		$status     = $status_map[ $action ];
		$user       = get_userdata( (int) $row->instructor_id );
		$balance    = SV_P2_Instructors::balance( (int) $row->instructor_id );
		$titles     = array(
			'approved' => __( 'Withdrawal approved', 'skillzversity-lms' ),
			'rejected' => __( 'Withdrawal rejected', 'skillzversity-lms' ),
			'paid'     => __( 'Withdrawal paid', 'skillzversity-lms' ),
		);
		$body = sprintf(
			/* translators: 1: amount, 2: status */
			__( 'Your withdrawal request of %1$s has been %2$s.', 'skillzversity-lms' ),
			SV_Replica_Core::money( $row->amount ),
			$status
		);
		if ( 'rejected' === $status ) {
			$body .= ' ' . __( 'The amount has been returned to your withdrawable balance.', 'skillzversity-lms' );
		}
		if ( '' !== $note ) {
			$body .= "\n\n" . $note;
		}
		if ( class_exists( 'SV_Notifications_Center' ) ) {
			SV_Notifications_Center::notify( (int) $row->instructor_id, 'withdrawal', $titles[ $status ], $body, home_url( '/' ) );
		}
		if ( $user && apply_filters( 'svr_withdraw_email_enabled', true ) ) {
			wp_mail( $user->user_email, $titles[ $status ] . ' — ' . get_bloginfo( 'name' ), $body );
		}
		$messages = array(
			'approved' => __( 'Withdrawal approved. The amount stays committed until you mark it paid.', 'skillzversity-lms' ),
			'rejected' => __( 'Withdrawal rejected. The balance has been restored.', 'skillzversity-lms' ),
			'paid'     => __( 'Withdrawal marked as paid.', 'skillzversity-lms' ),
		);
		SV_Replica_Core::json_ok( array( 'reload' => true, 'status' => $status, 'withdrawable' => $balance['withdrawable'] ), $messages[ $status ] );
	}
}
