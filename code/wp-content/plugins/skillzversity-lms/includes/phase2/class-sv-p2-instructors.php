<?php
/**
 * Phase 2 (Workstream C): Instructor applications, profiles, earnings
 * ledger and withdrawal requests.
 *
 * Money movement stays manual: withdrawals are approved/paid by an admin
 * outside the site and recorded here with a reference note. This file
 * never calls a payment gateway.
 *
 * Tables (dbDelta, option sv_p2c_db_version):
 *  - sv_instructor_applications
 *  - sv_earnings   (unique per order+course)
 *  - sv_withdrawals
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_P2_Instructors {

	private static $registered = false;
	const DB_VERSION = '1.3.0';
	const ROLE       = 'sv_instructor';

	public static function register() {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;

		self::maybe_create_tables();

		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 30 );
		add_shortcode( 'sv_instructor_apply', array( __CLASS__, 'shortcode_apply' ) );
		add_shortcode( 'sv_instructor_earnings', array( __CLASS__, 'shortcode_earnings' ) );
		add_shortcode( 'sv_instructor_profile_edit', array( __CLASS__, 'shortcode_profile_edit' ) );

		add_action( 'admin_post_sv_p2_apply_instructor', array( __CLASS__, 'handle_apply' ) );
		add_action( 'admin_post_sv_p2_review_application', array( __CLASS__, 'handle_review_application' ) );
		add_action( 'admin_post_sv_p2_request_withdrawal', array( __CLASS__, 'handle_request_withdrawal' ) );
		add_action( 'admin_post_sv_p2_withdrawal_action', array( __CLASS__, 'handle_withdrawal_action' ) );
		add_action( 'admin_post_sv_p2_save_commission', array( __CLASS__, 'handle_save_commission' ) );
		add_action( 'admin_post_sv_p2_save_profile', array( __CLASS__, 'handle_save_profile' ) );
		add_action( 'admin_post_sv_p2_backfill_earnings', array( __CLASS__, 'handle_backfill' ) );

		// Earnings ledger from WooCommerce order lifecycle.
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'record_order_earnings' ), 20 );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'record_order_earnings' ), 20 );
		add_action( 'woocommerce_payment_complete', array( __CLASS__, 'record_order_earnings' ), 20 );
		add_action( 'woocommerce_order_status_refunded', array( __CLASS__, 'reverse_order_earnings' ), 20 );
		add_action( 'woocommerce_order_status_cancelled', array( __CLASS__, 'reverse_order_earnings' ), 20 );

		// Instructor profile fields on wp-admin user screens.
		add_action( 'show_user_profile', array( __CLASS__, 'profile_fields' ) );
		add_action( 'edit_user_profile', array( __CLASS__, 'profile_fields' ) );
		add_action( 'personal_options_update', array( __CLASS__, 'save_profile_fields' ) );
		add_action( 'edit_user_profile_update', array( __CLASS__, 'save_profile_fields' ) );
		add_filter( 'get_avatar', array( __CLASS__, 'filter_avatar' ), 10, 5 );

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			WP_CLI::add_command( 'sv p2-backfill-earnings', static function () {
				$result = self::backfill_earnings();
				WP_CLI::success( sprintf( 'Earnings backfill complete. Orders scanned: %d, ledger rows created/updated: %d.', $result['orders'], $result['rows'] ) );
			} );
			WP_CLI::add_command( 'sv p2-migrate-tutor-history', static function ( $args, $assoc_args ) {
				$file = $assoc_args['file'] ?? '';
				if ( ! $file || ! file_exists( $file ) ) {
					WP_CLI::error( 'Pass --file=<tutor-history-export.json> (read-only export from the live Tutor site).' );
				}
				$data = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				if ( ! is_array( $data ) ) {
					WP_CLI::error( 'Export file is not valid JSON.' );
				}
				$report = self::migrate_tutor_history( $data );
				foreach ( $report['log'] as $line ) {
					WP_CLI::log( $line );
				}
				foreach ( $report['balances'] as $uid => $balance ) {
					WP_CLI::log( sprintf( 'Instructor %d withdrawable balance: %s', $uid, number_format( $balance, 2 ) ) );
				}
				WP_CLI::success( 'Tutor history migration complete.' );
			} );
		}
	}

	// ---------------------------------------------------------------------
	// Tables
	// ---------------------------------------------------------------------

	public static function maybe_create_tables() {
		if ( get_option( 'sv_p2c_db_version' ) === self::DB_VERSION ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset      = $wpdb->get_charset_collate();
		$applications = SV_DB::table( 'instructor_applications' );
		$earnings     = SV_DB::table( 'earnings' );
		$withdrawals  = SV_DB::table( 'withdrawals' );

		dbDelta( "CREATE TABLE {$applications} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT UNSIGNED NOT NULL,
			expertise VARCHAR(190) NOT NULL DEFAULT '',
			bio TEXT NULL,
			sample_url VARCHAR(255) NOT NULL DEFAULT '',
			status VARCHAR(20) NOT NULL DEFAULT 'pending',
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			reviewed_at DATETIME NULL,
			reviewed_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY (id),
			KEY status (status),
			KEY user_id (user_id)
		) {$charset};" );

		dbDelta( "CREATE TABLE {$earnings} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			source VARCHAR(20) NOT NULL DEFAULT 'woo',
			order_id BIGINT UNSIGNED NOT NULL,
			course_id BIGINT UNSIGNED NOT NULL,
			instructor_id BIGINT UNSIGNED NOT NULL,
			gross_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
			commission_percent DECIMAL(5,2) NOT NULL DEFAULT 0,
			amount DECIMAL(12,2) NOT NULL DEFAULT 0,
			fee_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
			status VARCHAR(20) NOT NULL DEFAULT 'pending',
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at DATETIME NULL,
			PRIMARY KEY (id),
			UNIQUE KEY source_order_course_instr_status (source, order_id, course_id, instructor_id, status),
			KEY instructor_status (instructor_id, status),
			KEY course_id (course_id)
		) {$charset};" );

		// v1.1/v1.2: drop superseded unique keys. Opening-balance rows from
		// the Tutor history migration share order_id 0 and are aggregated
		// per status, so uniqueness includes source + instructor + status.
		foreach ( array( 'order_course', 'source_order_course_instructor' ) as $old_key_name ) {
			$old_key = $wpdb->get_var( $wpdb->prepare( "SHOW INDEX FROM {$earnings} WHERE Key_name = %s", $old_key_name ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $old_key ) {
				$wpdb->query( "ALTER TABLE {$earnings} DROP INDEX {$old_key_name}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
		}

		dbDelta( "CREATE TABLE {$withdrawals} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			instructor_id BIGINT UNSIGNED NOT NULL,
			amount DECIMAL(12,2) NOT NULL DEFAULT 0,
			method VARCHAR(32) NOT NULL DEFAULT '',
			status VARCHAR(20) NOT NULL DEFAULT 'pending',
			reference VARCHAR(255) NOT NULL DEFAULT '',
			admin_note TEXT NULL,
			requested_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			processed_at DATETIME NULL,
			processed_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY (id),
			KEY instructor_status (instructor_id, status),
			KEY status (status)
		) {$charset};" );

		update_option( 'sv_p2c_db_version', self::DB_VERSION );
	}

	// ---------------------------------------------------------------------
	// Helpers
	// ---------------------------------------------------------------------

	public static function is_instructor( $user_id ) {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return false;
		}
		if ( in_array( self::ROLE, (array) $user->roles, true ) || user_can( $user_id, 'sv_manage_courses' ) ) {
			return true;
		}
		// Migrated Tutor instructors may hold neither the SV role nor the
		// cap yet, but they are instructors of record on their courses
		// (_sv_instructor_id meta or course author) and must reach their
		// earnings/profile without re-applying.
		$courses = get_posts( array(
			'post_type'      => 'sv_course',
			'post_status'    => 'any',
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'author'         => (int) $user_id,
		) );
		if ( $courses ) {
			return true;
		}
		$courses = get_posts( array(
			'post_type'      => 'sv_course',
			'post_status'    => 'any',
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'meta_query'     => array( array( 'key' => '_sv_instructor_id', 'value' => (int) $user_id ) ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		) );
		return ! empty( $courses );
	}

	/** Commission percent for an instructor (user meta, else settings default). */
	public static function commission_percent( $user_id ) {
		$meta = get_user_meta( $user_id, 'sv_commission_percent', true );
		if ( '' !== $meta && null !== $meta ) {
			return max( 0, min( 100, (float) $meta ) );
		}
		if ( class_exists( 'SV_P2_Tools' ) ) {
			return SV_P2_Tools::default_commission();
		}
		return max( 0, min( 100, (float) get_option( 'sv_p2_commission_default', 50 ) ) );
	}

	public static function min_withdrawal() {
		if ( class_exists( 'SV_Settings' ) && null !== get_option( SV_Settings::OPTION, null ) ) {
			return max( 0, SV_Settings::num( 'withdraw_minimum', 50 ) );
		}
		if ( class_exists( 'SV_P2_Tools' ) ) {
			return SV_P2_Tools::min_withdrawal();
		}
		return max( 0, (float) get_option( 'sv_p2_min_withdrawal', 50 ) );
	}

	/** Payout methods instructors may choose (Monetization → Withdraw Method). */
	public static function withdraw_methods() {
		$allowed = array( 'bank', 'paypal', 'echeck' );
		if ( class_exists( 'SV_Settings' ) && null !== get_option( SV_Settings::OPTION, null ) ) {
			$methods = SV_Settings::get( 'withdraw_methods', array() );
			$methods = is_array( $methods ) ? array_values( array_intersect( array_map( 'sanitize_key', $methods ), $allowed ) ) : array();
			// An empty list would strand every balance; bank transfer stays
			// available until at least one method is explicitly enabled.
			return empty( $methods ) ? array( 'bank' ) : $methods;
		}
		return array( 'bank' );
	}

	public static function withdraw_method_label( $method ) {
		$labels = array(
			'bank'   => __( 'Bank Transfer', 'skillzversity-lms' ),
			'paypal' => 'PayPal',
			'echeck' => 'eCheck',
		);
		return $labels[ $method ] ?? (string) $method;
	}

	/** Whether a ledger table has a column (fee_amount / method may pre-date the 1.3.0 dbDelta). */
	private static function has_column( $table, $column ) {
		static $cache = array();
		$key = $table . ':' . $column;
		if ( ! isset( $cache[ $key ] ) ) {
			global $wpdb;
			$found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$cache[ $key ] = ( $found === $column );
		}
		return $cache[ $key ];
	}

	public static function money( $amount ) {
		if ( class_exists( 'SV_P2_Tools' ) ) {
			return SV_P2_Tools::format_money( $amount );
		}
		return number_format_i18n( (float) $amount, 2 );
	}

	/** Balance summary: available earnings minus committed withdrawals. */
	public static function balance( $instructor_id ) {
		global $wpdb;
		$earnings    = SV_DB::table( 'earnings' );
		$withdrawals = SV_DB::table( 'withdrawals' );
		$available   = (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(amount),0) FROM {$earnings} WHERE instructor_id = %d AND status = 'available'", (int) $instructor_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$pending     = (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(amount),0) FROM {$earnings} WHERE instructor_id = %d AND status = 'pending'", (int) $instructor_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$committed   = (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(amount),0) FROM {$withdrawals} WHERE instructor_id = %d AND status IN ('pending','approved','paid')", (int) $instructor_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$paid_out    = (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(amount),0) FROM {$withdrawals} WHERE instructor_id = %d AND status = 'paid'", (int) $instructor_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array(
			'available_earnings' => $available,
			'pending_earnings'   => $pending,
			'withdrawable'       => max( 0, $available - $committed ),
			'paid_out'           => $paid_out,
		);
	}

	private static function notice_redirect( $url, $message, $error = false ) {
		set_transient( 'sv_p2_notice_' . get_current_user_id(), array( 'message' => $message, 'error' => $error ), 120 );
		wp_safe_redirect( $url );
		exit;
	}

	private static function front_notice( $message, $error = false ) {
		$referer = wp_get_referer() ? wp_get_referer() : home_url( '/' );
		self::notice_redirect( add_query_arg( 'sv_p2_notice', rawurlencode( $message ), $referer ), $message, $error );
	}

	// ---------------------------------------------------------------------
	// Earnings ledger
	// ---------------------------------------------------------------------

	/**
	 * Record (or refresh) ledger rows for one order. Idempotent via the
	 * UNIQUE(order_id, course_id) key: processing creates 'pending' rows,
	 * completion flips them to 'available'.
	 *
	 * @return int Rows created/updated.
	 */
	public static function record_order_earnings( $order_id ) {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return 0;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return 0;
		}
		$status = 'completed' === $order->get_status() ? 'available' : 'pending';
		if ( ! in_array( $order->get_status(), array( 'completed', 'processing' ), true ) && ! $order->is_paid() ) {
			return 0;
		}
		global $wpdb;
		$table = SV_DB::table( 'earnings' );
		$rows  = 0;
		// Aggregate per course first (an order could hold the same course twice).
		$per_course = array();
		foreach ( $order->get_items() as $item ) {
			$course_id = SV_Enrollment::course_for_product( $item->get_product_id() );
			if ( ! $course_id && $item->get_variation_id() ) {
				$course_id = SV_Enrollment::course_for_product( $item->get_variation_id() );
			}
			if ( ! $course_id ) {
				continue;
			}
			$per_course[ $course_id ] = ( $per_course[ $course_id ] ?? 0 ) + (float) $item->get_total();
		}
		foreach ( $per_course as $course_id => $gross ) {
			$instructor_id = SV_CPT::instructor_id( $course_id );
			if ( ! $instructor_id ) {
				continue;
			}
			$percent = self::commission_percent( $instructor_id );
			$amount  = round( $gross * $percent / 100, 2 );
			// Monetization → Fees: deduct the platform fee from the earning.
			$fee_amount = 0.0;
			if ( class_exists( 'SV_Settings' ) && SV_Settings::bool( 'fees_deduct' ) ) {
				$fee_value  = max( 0, SV_Settings::num( 'fees_amount', 0 ) );
				$fee        = 'percent' === SV_Settings::get( 'fees_type', 'percent' ) ? round( $amount * $fee_value / 100, 2 ) : round( $fee_value, 2 );
				$net        = max( 0, round( $amount - $fee, 2 ) );
				$fee_amount = round( $amount - $net, 2 );
				$amount     = $net;
			}
			$existing = $wpdb->get_row( $wpdb->prepare( "SELECT id, status FROM {$table} WHERE source = 'woo' AND order_id = %d AND course_id = %d", (int) $order_id, (int) $course_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $existing ) {
				if ( 'reversed' === $existing->status ) {
					continue;
				}
				$update = array(
					'gross_amount'       => $gross,
					'commission_percent' => $percent,
					'amount'             => $amount,
					'status'             => 'available' === $existing->status ? 'available' : $status,
					'updated_at'         => current_time( 'mysql' ),
				);
				if ( self::has_column( $table, 'fee_amount' ) ) {
					$update['fee_amount'] = $fee_amount;
				}
				$wpdb->update( $table, $update, array( 'id' => $existing->id ) );
			} else {
				$insert = array(
					'source'             => 'woo',
					'order_id'           => (int) $order_id,
					'course_id'          => (int) $course_id,
					'instructor_id'      => (int) $instructor_id,
					'gross_amount'       => $gross,
					'commission_percent' => $percent,
					'amount'             => $amount,
					'status'             => $status,
					'created_at'         => current_time( 'mysql' ),
				);
				if ( self::has_column( $table, 'fee_amount' ) ) {
					$insert['fee_amount'] = $fee_amount;
				}
				$wpdb->insert( $table, $insert );
			}
			$rows++;
		}
		return $rows;
	}

	public static function reverse_order_earnings( $order_id ) {
		global $wpdb;
		$table = SV_DB::table( 'earnings' );
		$wpdb->update( $table, array( 'status' => 'reversed', 'updated_at' => current_time( 'mysql' ) ), array( 'source' => 'woo', 'order_id' => (int) $order_id ) );
	}

	/** Backfill ledger rows for all existing paid orders. */
	public static function backfill_earnings() {
		$result = array( 'orders' => 0, 'rows' => 0 );
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return $result;
		}
		$orders = wc_get_orders( array(
			'status' => array( 'completed', 'processing' ),
			'limit'  => -1,
			'return' => 'ids',
		) );
		foreach ( (array) $orders as $order_id ) {
			$result['orders']++;
			$result['rows'] += self::record_order_earnings( $order_id );
		}
		return $result;
	}

	// ---------------------------------------------------------------------
	// Tutor history migration (live Tutor → SV ledger, read-only export)
	// ---------------------------------------------------------------------

	/** Map a Tutor post ID to its migrated SV post via _sv_tutor_source_id. */
	public static function tutor_source_map() {
		global $wpdb;
		$map  = array();
		$rows = $wpdb->get_results( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_sv_tutor_source_id'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( (array) $rows as $row ) {
			$map[ (int) $row->meta_value ] = (int) $row->post_id;
		}
		return $map;
	}

	private static function map_tutor_user( $tutor_user_id, $email ) {
		if ( $tutor_user_id && get_userdata( (int) $tutor_user_id ) ) {
			return (int) $tutor_user_id;
		}
		if ( $email ) {
			$user = get_user_by( 'email', $email );
			if ( $user ) {
				return $user->ID;
			}
		}
		// Preserve the original ID even when the account no longer exists
		// (attempts history); callers that need a live user check separately.
		return (int) $tutor_user_id;
	}

	/**
	 * Migrate a read-only Tutor history export into the SV ledger:
	 *  - tutor_earnings → opening-balance rows (source 'tutor_opening'),
	 *    aggregated per instructor+course+status. Tutor statuses map:
	 *    completed→available, incomplete→pending, cancelled/trash→reversed.
	 *  - tutor_withdraws → sv_withdrawals (approved→paid, since Tutor's
	 *    approved means the money was sent; pending/rejected preserved).
	 *  - tutor_quiz_attempts → sv_quiz_attempts (deduped), so the
	 *    gradebook reconciles with Tutor attempt counts.
	 *
	 * Idempotent: prior tutor_opening rows and Tutor-migrated withdrawals
	 * are replaced; attempts dedupe on user+quiz+started_at.
	 *
	 * Balance parity: Tutor's current_balance = SUM(instructor_amount
	 * where order_status='completed') − SUM(withdraws where approved).
	 * The mapping above reproduces that exactly in balance()['withdrawable']
	 * when no pending withdrawals exist.
	 *
	 * @param array $data Decoded export: earnings[], withdraws[], attempts[].
	 * @return array{log: string[], balances: array<int,float>, counts: array}
	 */
	public static function migrate_tutor_history( $data ) {
		global $wpdb;
		$log     = array();
		$counts  = array( 'earnings_rows' => 0, 'withdrawals' => 0, 'attempts' => 0, 'attempts_skipped' => 0 );
		$map     = self::tutor_source_map();
		$earnings_table    = SV_DB::table( 'earnings' );
		$withdrawals_table = SV_DB::table( 'withdrawals' );
		$attempts_table    = SV_DB::table( 'quiz_attempts' );

		// Replace prior migration output (idempotent re-runs).
		$wpdb->delete( $earnings_table, array( 'source' => 'tutor_opening' ) );
		$wpdb->query( "DELETE FROM {$withdrawals_table} WHERE reference LIKE 'Tutor withdraw #%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// --- Earnings → opening balances (aggregated) ---
		$status_map = array(
			'completed'  => 'available',
			'incomplete' => 'pending',
			'cancelled'  => 'reversed',
			'trash'      => 'reversed',
		);
		$groups = array();
		foreach ( (array) ( $data['earnings'] ?? array() ) as $row ) {
			$instructor = self::map_tutor_user( $row['user_id'] ?? 0, $row['user_email'] ?? '' );
			if ( ! $instructor || ! get_userdata( $instructor ) ) {
				continue;
			}
			$tutor_course = (int) ( $row['course_id'] ?? 0 );
			$course_id    = $map[ $tutor_course ] ?? 0;
			$status       = $status_map[ $row['order_status'] ?? '' ] ?? 'pending';
			$key          = $instructor . ':' . $course_id . ':' . $status;
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = array(
					'instructor_id' => $instructor,
					'course_id'     => $course_id,
					'status'        => $status,
					'amount'        => 0.0,
					'gross'         => 0.0,
					'rate_sum'      => 0.0,
					'rows'          => 0,
					'latest'        => '',
				);
			}
			$groups[ $key ]['amount']   += (float) ( $row['instructor_amount'] ?? 0 );
			$groups[ $key ]['gross']    += (float) ( $row['course_price_grand_total'] ?? 0 );
			$groups[ $key ]['rate_sum'] += (float) ( $row['instructor_rate'] ?? 0 );
			$groups[ $key ]['rows']++;
			if ( ( $row['created_at'] ?? '' ) > $groups[ $key ]['latest'] ) {
				$groups[ $key ]['latest'] = (string) $row['created_at'];
			}
		}
		foreach ( $groups as $group ) {
			$wpdb->insert( $earnings_table, array(
				'source'             => 'tutor_opening',
				'order_id'           => 0,
				'course_id'          => $group['course_id'],
				'instructor_id'      => $group['instructor_id'],
				'gross_amount'       => round( $group['gross'], 2 ),
				'commission_percent' => $group['rows'] ? round( $group['rate_sum'] / $group['rows'], 2 ) : 0,
				'amount'             => round( $group['amount'], 2 ),
				'status'             => $group['status'],
				'created_at'         => $group['latest'] ?: current_time( 'mysql' ),
			) );
			$counts['earnings_rows']++;
		}
		$log[] = sprintf( 'Earnings: %d Tutor rows aggregated into %d opening-balance ledger rows.', count( (array) ( $data['earnings'] ?? array() ) ), $counts['earnings_rows'] );

		// --- Withdrawals ---
		foreach ( (array) ( $data['withdraws'] ?? array() ) as $row ) {
			$instructor = self::map_tutor_user( $row['user_id'] ?? 0, $row['user_email'] ?? '' );
			if ( ! $instructor || ! get_userdata( $instructor ) ) {
				continue;
			}
			$tutor_status = (string) ( $row['status'] ?? 'pending' );
			$status       = 'approved' === $tutor_status ? 'paid' : ( in_array( $tutor_status, array( 'pending', 'rejected' ), true ) ? $tutor_status : 'pending' );
			$method       = '';
			if ( ! empty( $row['method_data'] ) ) {
				$decoded = @unserialize( (string) $row['method_data'], array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
				if ( is_array( $decoded ) && ! empty( $decoded['withdraw_method_name'] ) ) {
					$method = ' (' . sanitize_text_field( $decoded['withdraw_method_name'] ) . ')';
				}
			}
			$wpdb->insert( $withdrawals_table, array(
				'instructor_id' => $instructor,
				'amount'        => round( (float) ( $row['amount'] ?? 0 ), 2 ),
				'status'        => $status,
				'reference'     => 'Tutor withdraw #' . (int) ( $row['withdraw_id'] ?? 0 ) . $method,
				'admin_note'    => 'Migrated from Tutor LMS (status preserved; Tutor "approved" = paid out).',
				'requested_at'  => $row['created_at'] ?? current_time( 'mysql' ),
				'processed_at'  => $row['updated_at'] ?? null,
			) );
			$counts['withdrawals']++;
		}
		$log[] = sprintf( 'Withdrawals: %d migrated.', $counts['withdrawals'] );

		// --- Quiz attempts (gradebook reconciliation) ---
		// Interop with Workstream B's history migration: it tracks migrated
		// attempts in option sv_p2_hist_map_attempts (tutor_id => sv_id).
		// Skip attempts it already migrated, and record ours there too, so
		// the two migrations never duplicate an attempt whichever runs first.
		$b_map = get_option( 'sv_p2_hist_map_attempts', array() );
		$b_map = is_array( $b_map ) ? $b_map : array();
		foreach ( (array) ( $data['attempts'] ?? array() ) as $row ) {
			$quiz_id   = $map[ (int) ( $row['quiz_id'] ?? 0 ) ] ?? 0;
			$course_id = $map[ (int) ( $row['course_id'] ?? 0 ) ] ?? 0;
			$user_id   = self::map_tutor_user( $row['user_id'] ?? 0, $row['user_email'] ?? '' );
			if ( ! $quiz_id || ! $user_id ) {
				$counts['attempts_skipped']++;
				continue;
			}
			if ( isset( $b_map[ (int) ( $row['attempt_id'] ?? 0 ) ] ) ) {
				$counts['attempts_skipped']++;
				continue;
			}
			$started = (string) ( $row['attempt_started_at'] ?? current_time( 'mysql' ) );
			$exists  = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$attempts_table} WHERE user_id = %d AND quiz_id = %d AND created_at = %s", $user_id, $quiz_id, $started ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $exists ) {
				$counts['attempts_skipped']++;
				continue;
			}
			$total   = (float) ( $row['total_marks'] ?? 0 );
			$earned  = (float) ( $row['earned_marks'] ?? 0 );
			$score   = $total > 0 ? round( $earned * 100 / $total, 2 ) : 0;
			$status  = 'review_required' === ( $row['attempt_status'] ?? '' ) ? 'pending_review' : 'graded';
			$wpdb->insert( $attempts_table, array(
				'user_id'       => $user_id,
				'quiz_id'       => $quiz_id,
				'course_id'     => $course_id,
				'score_percent' => $score,
				'passed'        => 'pass' === ( $row['result'] ?? '' ) ? 1 : 0,
				'status'        => $status,
				'answers'       => wp_json_encode( array(
					'source'           => 'tutor_migration',
					'tutor_attempt_id' => (int) ( $row['attempt_id'] ?? 0 ),
					'earned_marks'     => $earned,
					'total_marks'      => $total,
					'tutor_result'     => (string) ( $row['result'] ?? '' ),
				) ),
				'created_at'    => $started,
			) );
			$b_map[ (int) ( $row['attempt_id'] ?? 0 ) ] = (int) $wpdb->insert_id;
			$counts['attempts']++;
		}
		update_option( 'sv_p2_hist_map_attempts', $b_map, false );
		$log[] = sprintf( 'Quiz attempts: %d migrated, %d skipped (already present or unmapped).', $counts['attempts'], $counts['attempts_skipped'] );

		// Post-migration balances for parity reporting.
		$balances = array();
		$instructor_ids = $wpdb->get_col( "SELECT DISTINCT instructor_id FROM {$earnings_table} WHERE source = 'tutor_opening'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( (array) $instructor_ids as $uid ) {
			$balances[ (int) $uid ] = self::balance( (int) $uid )['withdrawable'];
		}
		return array( 'log' => $log, 'balances' => $balances, 'counts' => $counts );
	}

	public static function handle_backfill() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'sv_p2_backfill_earnings' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'skillzversity-lms' ) );
		}
		$result = self::backfill_earnings();
		self::notice_redirect(
			admin_url( 'admin.php?page=sv-p2-earnings' ),
			sprintf( __( 'Earnings backfill complete: %1$d order(s) scanned, %2$d ledger row(s) created/updated.', 'skillzversity-lms' ), $result['orders'], $result['rows'] )
		);
	}

	// ---------------------------------------------------------------------
	// Instructor applications
	// ---------------------------------------------------------------------

	public static function shortcode_apply( $atts ) {
		if ( ! is_user_logged_in() ) {
			return '<div class="sv-lms sv-p2-apply"><p>' . esc_html__( 'Please log in to apply to become an instructor.', 'skillzversity-lms' ) . ' <a href="' . esc_url( wp_login_url( get_permalink() ) ) . '">' . esc_html__( 'Log in', 'skillzversity-lms' ) . '</a></p></div>';
		}
		$user_id = get_current_user_id();
		ob_start();
		?>
		<div class="sv-lms sv-p2-apply">
			<?php if ( isset( $_GET['sv_p2_notice'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<p class="sv-notice"><?php echo esc_html( sanitize_text_field( wp_unslash( $_GET['sv_p2_notice'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?></p>
			<?php endif; ?>
			<?php if ( self::is_instructor( $user_id ) ) : ?>
				<p><?php esc_html_e( 'You are already an instructor. Head to your instructor dashboard to create courses and track earnings.', 'skillzversity-lms' ); ?></p>
			<?php else : ?>
				<?php
				global $wpdb;
				$table   = SV_DB::table( 'instructor_applications' );
				$pending = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE user_id = %d AND status = 'pending' ORDER BY created_at DESC LIMIT 1", $user_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				?>
				<?php if ( $pending ) : ?>
					<p><?php echo esc_html( sprintf( __( 'Your application from %s is under review. We will email you once it has been decided.', 'skillzversity-lms' ), date_i18n( get_option( 'date_format' ), strtotime( $pending->created_at ) ) ) ); ?></p>
				<?php else : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="sv_p2_apply_instructor">
						<?php wp_nonce_field( 'sv_p2_apply_instructor' ); ?>
						<p><label><?php esc_html_e( 'Your area of expertise', 'skillzversity-lms' ); ?><br>
							<input type="text" name="expertise" required maxlength="190" placeholder="<?php esc_attr_e( 'e.g. Data Analysis with Excel & Power BI', 'skillzversity-lms' ); ?>"></label></p>
						<p><label><?php esc_html_e( 'Short bio', 'skillzversity-lms' ); ?><br>
							<textarea name="bio" rows="5" required placeholder="<?php esc_attr_e( 'Your experience, credentials and what you want to teach…', 'skillzversity-lms' ); ?>"></textarea></label></p>
						<p><label><?php esc_html_e( 'Sample lesson or profile link', 'skillzversity-lms' ); ?><br>
							<input type="url" name="sample_url" placeholder="https://"></label></p>
						<p><button type="submit" class="sv-btn sv-btn--primary"><?php esc_html_e( 'Submit application', 'skillzversity-lms' ); ?></button></p>
					</form>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
		return ob_get_clean();
	}

	public static function handle_apply() {
		if ( ! is_user_logged_in() ) {
			wp_die( esc_html__( 'Please log in first.', 'skillzversity-lms' ) );
		}
		if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'sv_p2_apply_instructor' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'skillzversity-lms' ) );
		}
		$user_id   = get_current_user_id();
		$expertise = isset( $_POST['expertise'] ) ? sanitize_text_field( wp_unslash( $_POST['expertise'] ) ) : '';
		$bio       = isset( $_POST['bio'] ) ? sanitize_textarea_field( wp_unslash( $_POST['bio'] ) ) : '';
		$sample    = isset( $_POST['sample_url'] ) ? esc_url_raw( wp_unslash( $_POST['sample_url'] ) ) : '';
		if ( '' === $expertise || '' === $bio ) {
			self::front_notice( __( 'Please add your expertise and a short bio.', 'skillzversity-lms' ), true );
		}
		global $wpdb;
		$table   = SV_DB::table( 'instructor_applications' );
		$pending = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE user_id = %d AND status = 'pending'", $user_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $pending ) {
			self::front_notice( __( 'You already have an application under review.', 'skillzversity-lms' ) );
		}
		$wpdb->insert( $table, array(
			'user_id'    => $user_id,
			'expertise'  => $expertise,
			'bio'        => $bio,
			'sample_url' => $sample,
			'status'     => 'pending',
			'created_at' => current_time( 'mysql' ),
		) );
		do_action( 'sv_p2_instructor_application_submitted', $user_id, (int) $wpdb->insert_id );
		self::front_notice( __( 'Application submitted. We will email you once it has been reviewed.', 'skillzversity-lms' ) );
	}

	public static function handle_review_application() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'sv_p2_review_application' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'skillzversity-lms' ) );
		}
		$app_id  = isset( $_POST['application_id'] ) ? absint( $_POST['application_id'] ) : 0;
		$decision = isset( $_POST['decision'] ) && 'approve' === $_POST['decision'] ? 'approved' : 'rejected';
		global $wpdb;
		$table = SV_DB::table( 'instructor_applications' );
		$app   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $app_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $app ) {
			self::notice_redirect( admin_url( 'admin.php?page=sv-p2-applications' ), __( 'Application not found.', 'skillzversity-lms' ), true );
		}
		$wpdb->update( $table, array(
			'status'      => $decision,
			'reviewed_at' => current_time( 'mysql' ),
			'reviewed_by' => get_current_user_id(),
		), array( 'id' => $app_id ) );

		if ( 'approved' === $decision ) {
			// Reuse the existing SV Instructor role (created in Phase 1).
			if ( ! get_role( self::ROLE ) ) {
				SV_DB::add_roles_and_caps();
			}
			$user = get_userdata( $app->user_id );
			if ( $user ) {
				$user->add_role( self::ROLE );
				update_user_meta( $app->user_id, 'sv_instructor_expertise', $app->expertise );
				update_user_meta( $app->user_id, 'sv_instructor_bio', $app->bio );
				if ( '' === (string) get_user_meta( $app->user_id, 'description', true ) ) {
					update_user_meta( $app->user_id, 'description', $app->bio );
				}
			}
			do_action( 'sv_p2_instructor_approved', (int) $app->user_id, $app_id );
		}
		do_action( 'sv_p2_instructor_application_reviewed', (int) $app->user_id, $app_id, $decision );
		self::notice_redirect(
			admin_url( 'admin.php?page=sv-p2-applications' ),
			'approved' === $decision ? __( 'Application approved — instructor role assigned.', 'skillzversity-lms' ) : __( 'Application rejected.', 'skillzversity-lms' )
		);
	}

	// ---------------------------------------------------------------------
	// Withdrawals
	// ---------------------------------------------------------------------

	/** Create a withdrawal request. Returns withdrawal ID or WP_Error. */
	public static function request_withdrawal( $instructor_id, $amount, $method = '' ) {
		$amount  = round( (float) $amount, 2 );
		$min     = self::min_withdrawal();
		$methods = self::withdraw_methods();
		$method  = sanitize_key( (string) $method );
		if ( '' === $method ) {
			$method = $methods[0];
		}
		if ( ! in_array( $method, $methods, true ) ) {
			return new WP_Error( 'sv_p2_bad_method', __( 'That withdrawal method is not available. Choose one of the enabled payout methods.', 'skillzversity-lms' ) );
		}
		if ( $amount <= 0 ) {
			return new WP_Error( 'sv_p2_bad_amount', __( 'Enter a valid amount.', 'skillzversity-lms' ) );
		}
		if ( $amount < $min ) {
			return new WP_Error( 'sv_p2_below_min', sprintf( __( 'The minimum withdrawal is %s.', 'skillzversity-lms' ), self::money( $min ) ) );
		}
		$balance = self::balance( $instructor_id );
		if ( $amount > $balance['withdrawable'] ) {
			return new WP_Error( 'sv_p2_insufficient', sprintf( __( 'Your withdrawable balance is %s.', 'skillzversity-lms' ), self::money( $balance['withdrawable'] ) ) );
		}
		global $wpdb;
		$table  = SV_DB::table( 'withdrawals' );
		$insert = array(
			'instructor_id' => (int) $instructor_id,
			'amount'        => $amount,
			'status'        => 'pending',
			'requested_at'  => current_time( 'mysql' ),
		);
		if ( self::has_column( $table, 'method' ) ) {
			$insert['method'] = $method;
		}
		$wpdb->insert( $table, $insert );
		$id = (int) $wpdb->insert_id;
		do_action( 'sv_p2_withdraw_status_changed', $id, 'pending', (int) $instructor_id );
		return $id;
	}

	public static function handle_request_withdrawal() {
		if ( ! is_user_logged_in() ) {
			wp_die( esc_html__( 'Please log in first.', 'skillzversity-lms' ) );
		}
		if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'sv_p2_request_withdrawal' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'skillzversity-lms' ) );
		}
		$user_id = get_current_user_id();
		if ( ! self::is_instructor( $user_id ) ) {
			self::front_notice( __( 'Only instructors can request withdrawals.', 'skillzversity-lms' ), true );
		}
		$amount = isset( $_POST['amount'] ) ? (float) $_POST['amount'] : 0;
		$method = isset( $_POST['method'] ) ? sanitize_key( wp_unslash( $_POST['method'] ) ) : '';
		$result = self::request_withdrawal( $user_id, $amount, $method );
		if ( is_wp_error( $result ) ) {
			self::front_notice( $result->get_error_message(), true );
		}
		self::front_notice( __( 'Withdrawal requested. We will email you as it is processed.', 'skillzversity-lms' ) );
	}

	/** Admin: approve / reject / mark paid (manual payout + reference). */
	public static function process_withdrawal( $withdrawal_id, $action, $reference = '', $note = '' ) {
		global $wpdb;
		$table      = SV_DB::table( 'withdrawals' );
		$withdrawal = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $withdrawal_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $withdrawal ) {
			return new WP_Error( 'sv_p2_no_withdrawal', __( 'Withdrawal not found.', 'skillzversity-lms' ) );
		}
		$map = array( 'approve' => 'approved', 'reject' => 'rejected', 'paid' => 'paid' );
		if ( ! isset( $map[ $action ] ) ) {
			return new WP_Error( 'sv_p2_bad_action', __( 'Unknown action.', 'skillzversity-lms' ) );
		}
		$status = $map[ $action ];
		// Paid can follow approved (or pending in one step); rejected is final.
		if ( 'rejected' === $withdrawal->status || 'paid' === $withdrawal->status ) {
			return new WP_Error( 'sv_p2_final', __( 'This withdrawal is already finalised.', 'skillzversity-lms' ) );
		}
		$wpdb->update( $table, array(
			'status'       => $status,
			'reference'    => sanitize_text_field( $reference ),
			'admin_note'   => sanitize_textarea_field( $note ),
			'processed_at' => current_time( 'mysql' ),
			'processed_by' => get_current_user_id(),
		), array( 'id' => (int) $withdrawal_id ) );
		do_action( 'sv_p2_withdraw_status_changed', (int) $withdrawal_id, $status, (int) $withdrawal->instructor_id );
		return true;
	}

	public static function handle_withdrawal_action() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'sv_p2_withdrawal_action' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'skillzversity-lms' ) );
		}
		$id        = isset( $_POST['withdrawal_id'] ) ? absint( $_POST['withdrawal_id'] ) : 0;
		$action    = isset( $_POST['withdrawal_action'] ) ? sanitize_key( wp_unslash( $_POST['withdrawal_action'] ) ) : '';
		$reference = isset( $_POST['reference'] ) ? sanitize_text_field( wp_unslash( $_POST['reference'] ) ) : '';
		$note      = isset( $_POST['admin_note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['admin_note'] ) ) : '';
		$result    = self::process_withdrawal( $id, $action, $reference, $note );
		if ( is_wp_error( $result ) ) {
			self::notice_redirect( admin_url( 'admin.php?page=sv-p2-earnings' ), $result->get_error_message(), true );
		}
		self::notice_redirect( admin_url( 'admin.php?page=sv-p2-earnings' ), __( 'Withdrawal updated.', 'skillzversity-lms' ) );
	}

	public static function handle_save_commission() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'sv_p2_save_commission' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'skillzversity-lms' ) );
		}
		$user_id = isset( $_POST['instructor_id'] ) ? absint( $_POST['instructor_id'] ) : 0;
		$percent = isset( $_POST['commission_percent'] ) ? (float) $_POST['commission_percent'] : 0;
		if ( $user_id && get_userdata( $user_id ) ) {
			update_user_meta( $user_id, 'sv_commission_percent', max( 0, min( 100, $percent ) ) );
		}
		self::notice_redirect( admin_url( 'admin.php?page=sv-p2-earnings' ), __( 'Commission updated. It applies to new sales.', 'skillzversity-lms' ) );
	}

	// ---------------------------------------------------------------------
	// Instructor profile (meta + avatar)
	// ---------------------------------------------------------------------

	public static function profile_fields( $user ) {
		if ( ! self::is_instructor( $user->ID ) && ! current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
		<h2><?php esc_html_e( 'Skillzversity instructor profile', 'skillzversity-lms' ); ?></h2>
		<table class="form-table">
			<tr><th><label for="sv_instructor_title"><?php esc_html_e( 'Title', 'skillzversity-lms' ); ?></label></th>
				<td><input type="text" name="sv_instructor_title" id="sv_instructor_title" class="regular-text" value="<?php echo esc_attr( get_user_meta( $user->ID, 'sv_instructor_title', true ) ); ?>" placeholder="<?php esc_attr_e( 'e.g. Senior Data Analyst', 'skillzversity-lms' ); ?>"></td></tr>
			<tr><th><label for="sv_instructor_expertise"><?php esc_html_e( 'Expertise', 'skillzversity-lms' ); ?></label></th>
				<td><input type="text" name="sv_instructor_expertise" id="sv_instructor_expertise" class="regular-text" value="<?php echo esc_attr( get_user_meta( $user->ID, 'sv_instructor_expertise', true ) ); ?>"></td></tr>
			<tr><th><label for="sv_instructor_bio"><?php esc_html_e( 'Instructor bio', 'skillzversity-lms' ); ?></label></th>
				<td><textarea name="sv_instructor_bio" id="sv_instructor_bio" rows="4" class="regular-text"><?php echo esc_textarea( get_user_meta( $user->ID, 'sv_instructor_bio', true ) ); ?></textarea></td></tr>
			<tr><th><label for="sv_avatar_url"><?php esc_html_e( 'Avatar image URL', 'skillzversity-lms' ); ?></label></th>
				<td><input type="url" name="sv_avatar_url" id="sv_avatar_url" class="regular-text" value="<?php echo esc_attr( get_user_meta( $user->ID, 'sv_avatar_url', true ) ); ?>">
				<p class="description"><?php esc_html_e( 'Optional. Overrides the Gravatar for this instructor.', 'skillzversity-lms' ); ?></p></td></tr>
			<?php if ( current_user_can( 'manage_options' ) ) : ?>
			<tr><th><label for="sv_commission_percent"><?php esc_html_e( 'Commission (%)', 'skillzversity-lms' ); ?></label></th>
				<td><input type="number" name="sv_commission_percent" id="sv_commission_percent" min="0" max="100" step="0.5" value="<?php echo esc_attr( self::commission_percent( $user->ID ) ); ?>">
				<p class="description"><?php esc_html_e( 'Share of each course sale paid to this instructor. Applies to new sales.', 'skillzversity-lms' ); ?></p></td></tr>
			<?php endif; ?>
		</table>
		<?php
	}

	public static function save_profile_fields( $user_id ) {
		if ( ! current_user_can( 'edit_user', $user_id ) ) {
			return;
		}
		if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'update-user_' . $user_id ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			return; // Core verifies its own nonce; this is belt-and-braces for direct posts.
		}
		if ( isset( $_POST['sv_instructor_title'] ) ) {
			update_user_meta( $user_id, 'sv_instructor_title', sanitize_text_field( wp_unslash( $_POST['sv_instructor_title'] ) ) );
		}
		if ( isset( $_POST['sv_instructor_expertise'] ) ) {
			update_user_meta( $user_id, 'sv_instructor_expertise', sanitize_text_field( wp_unslash( $_POST['sv_instructor_expertise'] ) ) );
		}
		if ( isset( $_POST['sv_instructor_bio'] ) ) {
			update_user_meta( $user_id, 'sv_instructor_bio', sanitize_textarea_field( wp_unslash( $_POST['sv_instructor_bio'] ) ) );
		}
		if ( isset( $_POST['sv_avatar_url'] ) ) {
			update_user_meta( $user_id, 'sv_avatar_url', esc_url_raw( wp_unslash( $_POST['sv_avatar_url'] ) ) );
		}
		if ( current_user_can( 'manage_options' ) && isset( $_POST['sv_commission_percent'] ) ) {
			update_user_meta( $user_id, 'sv_commission_percent', max( 0, min( 100, (float) $_POST['sv_commission_percent'] ) ) );
		}
	}

	public static function filter_avatar( $avatar, $id_or_email, $size, $default, $alt ) {
		$user_id = 0;
		if ( is_numeric( $id_or_email ) ) {
			$user_id = (int) $id_or_email;
		} elseif ( $id_or_email instanceof WP_User ) {
			$user_id = $id_or_email->ID;
		} elseif ( $id_or_email instanceof WP_Post ) {
			$user_id = (int) $id_or_email->post_author;
		} elseif ( is_string( $id_or_email ) && is_email( $id_or_email ) ) {
			$user = get_user_by( 'email', $id_or_email );
			$user_id = $user ? $user->ID : 0;
		}
		if ( $user_id ) {
			$url = get_user_meta( $user_id, 'sv_avatar_url', true );
			if ( $url ) {
				return '<img alt="' . esc_attr( $alt ) . '" src="' . esc_url( $url ) . '" class="avatar avatar-' . (int) $size . ' photo" width="' . (int) $size . '" height="' . (int) $size . '" loading="lazy">';
			}
		}
		return $avatar;
	}

	public static function shortcode_profile_edit( $atts ) {
		if ( ! is_user_logged_in() ) {
			return '<p>' . esc_html__( 'Please log in to edit your instructor profile.', 'skillzversity-lms' ) . '</p>';
		}
		$user_id = get_current_user_id();
		if ( ! self::is_instructor( $user_id ) ) {
			return '<p>' . esc_html__( 'Instructor profiles are available to approved instructors.', 'skillzversity-lms' ) . '</p>';
		}
		ob_start();
		?>
		<div class="sv-lms sv-p2-profile">
			<?php if ( isset( $_GET['sv_p2_notice'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<p class="sv-notice"><?php echo esc_html( sanitize_text_field( wp_unslash( $_GET['sv_p2_notice'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?></p>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="sv_p2_save_profile">
				<?php wp_nonce_field( 'sv_p2_save_profile' ); ?>
				<p><label><?php esc_html_e( 'Title', 'skillzversity-lms' ); ?><br>
					<input type="text" name="sv_instructor_title" value="<?php echo esc_attr( get_user_meta( $user_id, 'sv_instructor_title', true ) ); ?>" placeholder="<?php esc_attr_e( 'e.g. Senior Data Analyst', 'skillzversity-lms' ); ?>"></label></p>
				<p><label><?php esc_html_e( 'Expertise', 'skillzversity-lms' ); ?><br>
					<input type="text" name="sv_instructor_expertise" value="<?php echo esc_attr( get_user_meta( $user_id, 'sv_instructor_expertise', true ) ); ?>"></label></p>
				<p><label><?php esc_html_e( 'Bio', 'skillzversity-lms' ); ?><br>
					<textarea name="sv_instructor_bio" rows="5"><?php echo esc_textarea( get_user_meta( $user_id, 'sv_instructor_bio', true ) ); ?></textarea></label></p>
				<p><label><?php esc_html_e( 'Avatar image URL', 'skillzversity-lms' ); ?><br>
					<input type="url" name="sv_avatar_url" value="<?php echo esc_attr( get_user_meta( $user_id, 'sv_avatar_url', true ) ); ?>" placeholder="https://"></label></p>
				<p><button type="submit" class="sv-btn sv-btn--primary"><?php esc_html_e( 'Save profile', 'skillzversity-lms' ); ?></button></p>
			</form>
		</div>
		<?php
		return ob_get_clean();
	}

	public static function handle_save_profile() {
		if ( ! is_user_logged_in() ) {
			wp_die( esc_html__( 'Please log in first.', 'skillzversity-lms' ) );
		}
		if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'sv_p2_save_profile' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'skillzversity-lms' ) );
		}
		$user_id = get_current_user_id();
		update_user_meta( $user_id, 'sv_instructor_title', isset( $_POST['sv_instructor_title'] ) ? sanitize_text_field( wp_unslash( $_POST['sv_instructor_title'] ) ) : '' );
		update_user_meta( $user_id, 'sv_instructor_expertise', isset( $_POST['sv_instructor_expertise'] ) ? sanitize_text_field( wp_unslash( $_POST['sv_instructor_expertise'] ) ) : '' );
		update_user_meta( $user_id, 'sv_instructor_bio', isset( $_POST['sv_instructor_bio'] ) ? sanitize_textarea_field( wp_unslash( $_POST['sv_instructor_bio'] ) ) : '' );
		update_user_meta( $user_id, 'sv_avatar_url', isset( $_POST['sv_avatar_url'] ) ? esc_url_raw( wp_unslash( $_POST['sv_avatar_url'] ) ) : '' );
		self::front_notice( __( 'Instructor profile saved.', 'skillzversity-lms' ) );
	}

	// ---------------------------------------------------------------------
	// Instructor earnings views (shortcode + admin)
	// ---------------------------------------------------------------------

	public static function earnings_rows( $instructor_id, $limit = 50 ) {
		global $wpdb;
		$table = SV_DB::table( 'earnings' );
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE instructor_id = %d ORDER BY created_at DESC LIMIT %d", (int) $instructor_id, (int) $limit ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	public static function withdrawal_rows( $instructor_id = 0, $limit = 50 ) {
		global $wpdb;
		$table = SV_DB::table( 'withdrawals' );
		if ( $instructor_id ) {
			return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE instructor_id = %d ORDER BY requested_at DESC LIMIT %d", (int) $instructor_id, (int) $limit ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} ORDER BY requested_at DESC LIMIT %d", (int) $limit ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	public static function shortcode_earnings( $atts ) {
		if ( ! is_user_logged_in() ) {
			return '<p>' . esc_html__( 'Please log in to view your earnings.', 'skillzversity-lms' ) . '</p>';
		}
		$user_id = get_current_user_id();
		if ( ! self::is_instructor( $user_id ) ) {
			return '<p>' . esc_html__( 'Earnings are available to approved instructors.', 'skillzversity-lms' ) . '</p>';
		}
		$balance = self::balance( $user_id );
		ob_start();
		?>
		<div class="sv-lms sv-p2-earnings">
			<?php if ( isset( $_GET['sv_p2_notice'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<p class="sv-notice"><?php echo esc_html( sanitize_text_field( wp_unslash( $_GET['sv_p2_notice'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?></p>
			<?php endif; ?>
			<div class="sv-stats" role="list">
				<div class="sv-stat"><span class="sv-stat__num"><?php echo esc_html( self::money( $balance['withdrawable'] ) ); ?></span><span class="sv-stat__label"><?php esc_html_e( 'Withdrawable balance', 'skillzversity-lms' ); ?></span></div>
				<div class="sv-stat"><span class="sv-stat__num"><?php echo esc_html( self::money( $balance['pending_earnings'] ) ); ?></span><span class="sv-stat__label"><?php esc_html_e( 'Pending (orders processing)', 'skillzversity-lms' ); ?></span></div>
				<div class="sv-stat"><span class="sv-stat__num"><?php echo esc_html( self::money( $balance['paid_out'] ) ); ?></span><span class="sv-stat__label"><?php esc_html_e( 'Paid out', 'skillzversity-lms' ); ?></span></div>
				<div class="sv-stat"><span class="sv-stat__num"><?php echo esc_html( self::commission_percent( $user_id ) ); ?>%</span><span class="sv-stat__label"><?php esc_html_e( 'Your commission', 'skillzversity-lms' ); ?></span></div>
			</div>

			<h3><?php esc_html_e( 'Request a withdrawal', 'skillzversity-lms' ); ?></h3>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="sv_p2_request_withdrawal">
				<?php wp_nonce_field( 'sv_p2_request_withdrawal' ); ?>
				<p><label><?php echo esc_html( sprintf( __( 'Amount (minimum %s)', 'skillzversity-lms' ), self::money( self::min_withdrawal() ) ) ); ?><br>
					<input type="number" name="amount" min="0" step="0.01" required></label>
				<label><?php esc_html_e( 'Payout method', 'skillzversity-lms' ); ?><br>
					<select name="method">
						<?php foreach ( self::withdraw_methods() as $m ) : ?>
							<option value="<?php echo esc_attr( $m ); ?>"><?php echo esc_html( self::withdraw_method_label( $m ) ); ?></option>
						<?php endforeach; ?>
					</select></label>
					<button type="submit" class="sv-btn sv-btn--primary"><?php esc_html_e( 'Request withdrawal', 'skillzversity-lms' ); ?></button></p>
			</form>

			<h3><?php esc_html_e( 'Earnings history', 'skillzversity-lms' ); ?></h3>
			<?php $earnings = self::earnings_rows( $user_id ); ?>
			<?php if ( empty( $earnings ) ) : ?>
				<p><?php esc_html_e( 'No earnings yet. Sales of your courses will appear here.', 'skillzversity-lms' ); ?></p>
			<?php else : ?>
				<table class="sv-table">
					<thead><tr><th><?php esc_html_e( 'Date', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Course', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Sale', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Your share', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Status', 'skillzversity-lms' ); ?></th></tr></thead>
					<tbody>
					<?php foreach ( $earnings as $row ) : ?>
						<tr><td><?php echo esc_html( date_i18n( get_option( 'date_format' ), strtotime( $row->created_at ) ) ); ?></td>
						<td><?php echo esc_html( get_the_title( $row->course_id ) ); ?></td>
						<td><?php echo esc_html( self::money( $row->gross_amount ) ); ?></td>
						<td><?php echo esc_html( self::money( $row->amount ) ); ?> (<?php echo esc_html( $row->commission_percent ); ?>%)<?php if ( ! empty( $row->fee_amount ) ) : ?><br><small><?php echo esc_html( sprintf( __( 'after %s platform fee', 'skillzversity-lms' ), self::money( $row->fee_amount ) ) ); ?></small><?php endif; ?></td>
						<td><?php echo esc_html( ucfirst( $row->status ) ); ?></td></tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>

			<h3><?php esc_html_e( 'Withdrawals', 'skillzversity-lms' ); ?></h3>
			<?php $withdrawals = self::withdrawal_rows( $user_id ); ?>
			<?php if ( empty( $withdrawals ) ) : ?>
				<p><?php esc_html_e( 'No withdrawal requests yet.', 'skillzversity-lms' ); ?></p>
			<?php else : ?>
				<table class="sv-table">
					<thead><tr><th><?php esc_html_e( 'Requested', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Amount', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Method', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Status', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Reference', 'skillzversity-lms' ); ?></th></tr></thead>
					<tbody>
					<?php foreach ( $withdrawals as $row ) : ?>
						<tr><td><?php echo esc_html( date_i18n( get_option( 'date_format' ), strtotime( $row->requested_at ) ) ); ?></td>
						<td><?php echo esc_html( self::money( $row->amount ) ); ?></td>
						<td><?php echo esc_html( ! empty( $row->method ) ? self::withdraw_method_label( $row->method ) : '—' ); ?></td>
						<td><?php echo esc_html( ucfirst( $row->status ) ); ?></td>
						<td><?php echo esc_html( $row->reference ); ?></td></tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
		return ob_get_clean();
	}

	// ---------------------------------------------------------------------
	// Admin pages
	// ---------------------------------------------------------------------

	public static function menu() {
		add_submenu_page( 'skillzversity-lms', __( 'Instructor Applications', 'skillzversity-lms' ), __( 'Instructor Applications', 'skillzversity-lms' ), 'manage_options', 'sv-p2-applications', array( __CLASS__, 'page_applications' ) );
		add_submenu_page( 'skillzversity-lms', __( 'Earnings & Withdrawals', 'skillzversity-lms' ), __( 'Earnings & Withdrawals', 'skillzversity-lms' ), 'sv_view_financial_reports', 'sv-p2-earnings', array( __CLASS__, 'page_earnings' ) );
	}

	public static function page_applications() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		global $wpdb;
		$table = SV_DB::table( 'instructor_applications' );
		$apps  = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY FIELD(status,'pending','approved','rejected'), created_at DESC LIMIT 100" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		?>
		<div class="wrap sv-p2">
			<h1><?php esc_html_e( 'Instructor Applications', 'skillzversity-lms' ); ?></h1>
			<p><?php esc_html_e( 'Students apply with the [sv_instructor_apply] shortcode. Approving assigns the SV Instructor role and copies their bio to their instructor profile.', 'skillzversity-lms' ); ?></p>
			<?php if ( empty( $apps ) ) : ?>
				<p><?php esc_html_e( 'No applications yet.', 'skillzversity-lms' ); ?></p>
			<?php else : ?>
				<table class="widefat striped">
					<thead><tr><th><?php esc_html_e( 'Applicant', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Expertise', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Bio', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Sample', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Status', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Action', 'skillzversity-lms' ); ?></th></tr></thead>
					<tbody>
					<?php foreach ( $apps as $app ) : ?>
						<?php $user = get_userdata( $app->user_id ); ?>
						<tr>
							<td><strong><?php echo esc_html( $user ? $user->display_name : ( '#' . $app->user_id ) ); ?></strong><br><span class="description"><?php echo esc_html( $user ? $user->user_email : '' ); ?> · <?php echo esc_html( date_i18n( get_option( 'date_format' ), strtotime( $app->created_at ) ) ); ?></span></td>
							<td><?php echo esc_html( $app->expertise ); ?></td>
							<td><?php echo esc_html( mb_strimwidth( (string) $app->bio, 0, 220, '…' ) ); ?></td>
							<td><?php echo $app->sample_url ? '<a href="' . esc_url( $app->sample_url ) . '" target="_blank" rel="noopener">' . esc_html__( 'View', 'skillzversity-lms' ) . '</a>' : '—'; ?></td>
							<td><?php echo esc_html( ucfirst( $app->status ) ); ?></td>
							<td>
								<?php if ( 'pending' === $app->status ) : ?>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline">
										<input type="hidden" name="action" value="sv_p2_review_application">
										<input type="hidden" name="application_id" value="<?php echo esc_attr( $app->id ); ?>">
										<?php wp_nonce_field( 'sv_p2_review_application' ); ?>
										<button class="button button-primary" name="decision" value="approve"><?php esc_html_e( 'Approve', 'skillzversity-lms' ); ?></button>
										<button class="button" name="decision" value="reject"><?php esc_html_e( 'Reject', 'skillzversity-lms' ); ?></button>
									</form>
								<?php else : ?>—<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}

	public static function page_earnings() {
		if ( ! current_user_can( 'sv_view_financial_reports' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		$is_admin = current_user_can( 'manage_options' );
		?>
		<div class="wrap sv-p2">
			<h1><?php esc_html_e( 'Earnings & Withdrawals', 'skillzversity-lms' ); ?></h1>
			<?php if ( ! $is_admin ) : ?>
				<?php echo self::shortcode_earnings( array() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- renderer escapes internally. ?>
			<?php else : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-bottom:16px">
					<input type="hidden" name="action" value="sv_p2_backfill_earnings">
					<?php wp_nonce_field( 'sv_p2_backfill_earnings' ); ?>
					<?php submit_button( __( 'Backfill earnings from existing orders', 'skillzversity-lms' ), 'secondary', 'submit', false ); ?>
					<span class="description"><?php esc_html_e( 'Safe to re-run: rows are keyed by order + course. CLI: wp sv p2-backfill-earnings', 'skillzversity-lms' ); ?></span>
				</form>

				<h2><?php esc_html_e( 'Withdrawal requests', 'skillzversity-lms' ); ?></h2>
				<?php $withdrawals = self::withdrawal_rows( 0, 100 ); ?>
				<?php if ( empty( $withdrawals ) ) : ?>
					<p><?php esc_html_e( 'No withdrawal requests yet.', 'skillzversity-lms' ); ?></p>
				<?php else : ?>
					<table class="widefat striped">
						<thead><tr><th><?php esc_html_e( 'Instructor', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Amount', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Requested', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Status', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Process (payout is manual — record the reference)', 'skillzversity-lms' ); ?></th></tr></thead>
						<tbody>
						<?php foreach ( $withdrawals as $row ) : ?>
							<?php $user = get_userdata( $row->instructor_id ); ?>
							<tr>
								<td><strong><?php echo esc_html( $user ? $user->display_name : ( '#' . $row->instructor_id ) ); ?></strong><br><span class="description"><?php echo esc_html( $user ? $user->user_email : '' ); ?></span></td>
								<td><?php echo esc_html( self::money( $row->amount ) ); ?></td>
								<td><?php echo esc_html( date_i18n( get_option( 'date_format' ), strtotime( $row->requested_at ) ) ); ?></td>
								<td><?php echo esc_html( ucfirst( $row->status ) ); ?><?php echo $row->reference ? '<br><span class="description">' . esc_html( $row->reference ) . '</span>' : ''; ?></td>
								<td>
									<?php if ( in_array( $row->status, array( 'pending', 'approved' ), true ) ) : ?>
										<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
											<input type="hidden" name="action" value="sv_p2_withdrawal_action">
											<input type="hidden" name="withdrawal_id" value="<?php echo esc_attr( $row->id ); ?>">
											<?php wp_nonce_field( 'sv_p2_withdrawal_action' ); ?>
											<input type="text" name="reference" placeholder="<?php esc_attr_e( 'Payout reference (bank/Paystack ref)', 'skillzversity-lms' ); ?>" style="width:210px">
											<?php if ( 'pending' === $row->status ) : ?>
												<button class="button" name="withdrawal_action" value="approve"><?php esc_html_e( 'Approve', 'skillzversity-lms' ); ?></button>
												<button class="button" name="withdrawal_action" value="reject"><?php esc_html_e( 'Reject', 'skillzversity-lms' ); ?></button>
											<?php endif; ?>
											<button class="button button-primary" name="withdrawal_action" value="paid"><?php esc_html_e( 'Mark paid', 'skillzversity-lms' ); ?></button>
										</form>
									<?php else : ?>—<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>

				<h2><?php esc_html_e( 'Instructors & commissions', 'skillzversity-lms' ); ?></h2>
				<?php
				$instructors = get_users( array( 'role__in' => array( self::ROLE ), 'number' => 100 ) );
				// Also include course instructors who may not hold the role yet.
				global $wpdb;
				$earnings_table = SV_DB::table( 'earnings' );
				$earner_ids     = $wpdb->get_col( "SELECT DISTINCT instructor_id FROM {$earnings_table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$seen = array();
				foreach ( $instructors as $u ) {
					$seen[ $u->ID ] = $u;
				}
				foreach ( (array) $earner_ids as $uid ) {
					if ( ! isset( $seen[ (int) $uid ] ) ) {
						$u = get_userdata( $uid );
						if ( $u ) {
							$seen[ (int) $uid ] = $u;
						}
					}
				}
				?>
				<?php if ( empty( $seen ) ) : ?>
					<p><?php esc_html_e( 'No instructors yet.', 'skillzversity-lms' ); ?></p>
				<?php else : ?>
					<table class="widefat striped">
						<thead><tr><th><?php esc_html_e( 'Instructor', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Withdrawable', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Pending', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Paid out', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Commission %', 'skillzversity-lms' ); ?></th></tr></thead>
						<tbody>
						<?php foreach ( $seen as $u ) : ?>
							<?php $balance = self::balance( $u->ID ); ?>
							<tr>
								<td><strong><?php echo esc_html( $u->display_name ); ?></strong><br><span class="description"><?php echo esc_html( $u->user_email ); ?></span></td>
								<td><?php echo esc_html( self::money( $balance['withdrawable'] ) ); ?></td>
								<td><?php echo esc_html( self::money( $balance['pending_earnings'] ) ); ?></td>
								<td><?php echo esc_html( self::money( $balance['paid_out'] ) ); ?></td>
								<td>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline">
										<input type="hidden" name="action" value="sv_p2_save_commission">
										<input type="hidden" name="instructor_id" value="<?php echo esc_attr( $u->ID ); ?>">
										<?php wp_nonce_field( 'sv_p2_save_commission' ); ?>
										<input type="number" name="commission_percent" min="0" max="100" step="0.5" value="<?php echo esc_attr( self::commission_percent( $u->ID ) ); ?>" style="width:80px">
										<button class="button button-small"><?php esc_html_e( 'Save', 'skillzversity-lms' ); ?></button>
									</form>
								</td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>

				<h2><?php esc_html_e( 'Recent earnings ledger', 'skillzversity-lms' ); ?></h2>
				<?php
				$ledger = $wpdb->get_results( "SELECT * FROM {$earnings_table} ORDER BY created_at DESC LIMIT 50" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				?>
				<?php if ( empty( $ledger ) ) : ?>
					<p><?php esc_html_e( 'No ledger rows yet. Run the backfill above to import existing orders.', 'skillzversity-lms' ); ?></p>
				<?php else : ?>
					<table class="widefat striped">
						<thead><tr><th><?php esc_html_e( 'Order', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Course', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Instructor', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Sale', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Share', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Status', 'skillzversity-lms' ); ?></th></tr></thead>
						<tbody>
						<?php foreach ( $ledger as $row ) : ?>
							<?php $user = get_userdata( $row->instructor_id ); ?>
							<tr>
								<td>#<?php echo esc_html( $row->order_id ); ?></td>
								<td><?php echo esc_html( get_the_title( $row->course_id ) ); ?></td>
								<td><?php echo esc_html( $user ? $user->display_name : ( '#' . $row->instructor_id ) ); ?></td>
								<td><?php echo esc_html( self::money( $row->gross_amount ) ); ?></td>
								<td><?php echo esc_html( self::money( $row->amount ) ); ?> (<?php echo esc_html( $row->commission_percent ); ?>%)</td>
								<td><?php echo esc_html( ucfirst( $row->status ) ); ?></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}
}
