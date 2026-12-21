<?php
/**
 * Analytics Pro admin dashboard: overview, realtime, acquisition, content,
 * funnel, learning and revenue reports with SVG charts and CSV export.
 *
 * @package Skillzversity\Analytics
 */

namespace Skillzversity\Analytics\Pro;

defined( 'ABSPATH' ) || exit;

final class Dashboard_Pro {

	const CAP = 'sv_view_analytics';

	public static function init(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		add_action( 'wp_ajax_sv_ap_realtime', array( self::class, 'ajax_realtime' ) );
		add_action( 'admin_post_sv_ap_export', array( self::class, 'export' ) );
	}

	public static function grant_caps(): void {
		foreach ( array( 'administrator', 'sv_co_admin' ) as $role_name ) {
			$role = get_role( $role_name );
			if ( $role ) {
				$role->add_cap( self::CAP );
			}
		}
	}

	public static function menu(): void {
		add_menu_page(
			__( 'Analytics Pro', 'sv-analytics' ),
			__( 'Analytics Pro', 'sv-analytics' ),
			self::CAP,
			'sv-analytics-pro',
			array( self::class, 'render' ),
			'dashicons-chart-bar',
			58
		);
	}

	public static function assets( string $hook ): void {
		if ( 'toplevel_page_sv-analytics-pro' !== $hook ) {
			return;
		}
		$base = plugins_url( 'assets/', dirname( __DIR__, 2 ) . '/sv-analytics.php' );
		wp_enqueue_style( 'sv-ap-admin', $base . 'admin.css', array(), \Skillzversity\Analytics\VERSION );
		wp_enqueue_script( 'sv-ap-admin', $base . 'admin.js', array(), \Skillzversity\Analytics\VERSION, true );
		wp_localize_script( 'sv-ap-admin', 'SVAP_ADMIN', array(
			'ajax'  => admin_url( 'admin-ajax.php' ),
			'nonce' => wp_create_nonce( 'sv_ap_realtime' ),
		) );
	}

	private static function tab(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only tab selection.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview';
		return in_array( $tab, array( 'overview', 'realtime', 'audience', 'acquisition', 'content', 'funnel', 'learning', 'revenue', 'advisor' ), true ) ? $tab : 'overview';
	}

	public static function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'sv-analytics' ) );
		}
		$tab   = self::tab();
		$range = Reports::range();
		$tabs  = array(
			'overview'    => __( 'Overview', 'sv-analytics' ),
			'realtime'    => __( 'Realtime', 'sv-analytics' ),
			'audience'    => __( 'Audience', 'sv-analytics' ),
			'acquisition' => __( 'Acquisition', 'sv-analytics' ),
			'content'     => __( 'Content & Clicks', 'sv-analytics' ),
			'funnel'      => __( 'Funnels', 'sv-analytics' ),
			'learning'    => __( 'Learning', 'sv-analytics' ),
			'revenue'     => __( 'Revenue', 'sv-analytics' ),
			'advisor'     => __( 'AI Advisor', 'sv-analytics' ),
		);
		echo '<div class="wrap sv-ap">';
		echo '<h1>' . esc_html__( 'Analytics Pro', 'sv-analytics' ) . '</h1>';
		if ( ! \Skillzversity\Analytics\settings( 'fp_enabled' ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'First-party tracking is disabled in Settings > Skillzversity Analytics.', 'sv-analytics' ) . '</p></div>';
		}
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $key => $label ) {
			printf( '<a class="nav-tab %s" href="%s">%s</a>', $key === $tab ? 'nav-tab-active' : '', esc_url( add_query_arg( array( 'page' => 'sv-analytics-pro', 'tab' => $key ), admin_url( 'admin.php' ) ) ), esc_html( $label ) );
		}
		echo '</nav>';
		self::range_bar( $tab, $range );
		switch ( $tab ) {
			case 'realtime':
				self::tab_realtime();
				break;
			case 'audience':
				self::tab_audience( $range );
				break;
			case 'acquisition':
				self::tab_acquisition( $range );
				break;
			case 'content':
				self::tab_content( $range );
				break;
			case 'funnel':
				self::tab_funnel( $range );
				break;
			case 'learning':
				self::tab_learning( $range );
				break;
			case 'revenue':
				self::tab_revenue( $range );
				break;
			case 'advisor':
				self::tab_advisor();
				break;
			default:
				self::tab_overview( $range );
		}
		echo '</div>';
	}

	private static function range_bar( string $tab, array $range ): void {
		echo '<form method="get" class="sv-ap-range"><input type="hidden" name="page" value="sv-analytics-pro" /><input type="hidden" name="tab" value="' . esc_attr( $tab ) . '" />';
		foreach ( array( 7, 28, 90 ) as $d ) {
			printf( '<a class="button" href="%s">%d days</a> ', esc_url( add_query_arg( array( 'page' => 'sv-analytics-pro', 'tab' => $tab, 'days' => $d ), admin_url( 'admin.php' ) ) ), $d );
		}
		printf( '<label>%s <input type="date" name="from" value="%s" /></label> <label>%s <input type="date" name="to" value="%s" /></label> ', esc_html__( 'From', 'sv-analytics' ), esc_attr( substr( $range['start'], 0, 10 ) ), esc_html__( 'To', 'sv-analytics' ), esc_attr( gmdate( 'Y-m-d', strtotime( $range['end'] . ' -1 day' ) ) ) );
		echo '<label>' . esc_html__( 'Segment', 'sv-analytics' ) . ' <select name="segment">';
		foreach ( Segments::definitions() as $key => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $key ), selected( Segments::current(), $key, false ), esc_html( $label ) );
		}
		echo '</select></label> ';
		submit_button( __( 'Apply', 'sv-analytics' ), 'secondary', '', false );
		printf( ' <a class="button" href="%s">%s</a>', esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'sv_ap_export', 'report' => $tab, 'from' => substr( $range['start'], 0, 10 ), 'to' => gmdate( 'Y-m-d', strtotime( $range['end'] . ' -1 day' ) ) ), admin_url( 'admin-post.php' ) ), 'sv_ap_export' ) ), esc_html__( 'Export CSV', 'sv-analytics' ) );
		echo '<span class="sv-ap-range-label">' . esc_html( $range['label'] ) . '</span></form>';
	}

	private static function delta( float $now, float $prev ): string {
		if ( $prev <= 0 ) {
			return $now > 0 ? '<span class="sv-ap-up">new</span>' : '';
		}
		$pct = round( ( $now - $prev ) / $prev * 100, 1 );
		$cls = $pct >= 0 ? 'sv-ap-up' : 'sv-ap-down';
		return '<span class="' . $cls . '">' . ( $pct >= 0 ? '+' : '' ) . $pct . '%</span>';
	}

	private static function tab_overview( array $range ): void {
		$segment = Segments::current();
		if ( 'all' !== $segment ) {
			$now  = Reports::segmented_totals( $range['start'], $range['end'], $segment );
			$prev = Reports::segmented_totals( $range['prev_start'], $range['prev_end'], $segment );
			echo '<p class="description">' . esc_html__( 'Segment view: visitor/session/pageview cards are segment-filtered; purchase and learning totals remain site-wide (server events carry no session).', 'sv-analytics' ) . '</p>';
		} else {
			$now  = Reports::totals( $range['start'], $range['end'] );
			$prev = Reports::totals( $range['prev_start'], $range['prev_end'] );
		}
		$cards = array(
			array( __( 'Visitors', 'sv-analytics' ), number_format_i18n( $now['users'] ), self::delta( $now['users'], $prev['users'] ) ),
			array( __( 'New visitors', 'sv-analytics' ), number_format_i18n( $now['new_users'] ), self::delta( $now['new_users'], $prev['new_users'] ) ),
			array( __( 'Sessions', 'sv-analytics' ), number_format_i18n( $now['sess'] ), self::delta( $now['sess'], $prev['sess'] ) ),
			array( __( 'Pageviews', 'sv-analytics' ), number_format_i18n( $now['pv'] ), self::delta( $now['pv'], $prev['pv'] ) ),
			array( __( 'Conversion rate', 'sv-analytics' ), $now['conversion_rate'] . '%', self::delta( $now['conversion_rate'], $prev['conversion_rate'] ) ),
			array( __( 'Revenue', 'sv-analytics' ), number_format_i18n( $now['revenue'], 2 ), self::delta( $now['revenue'], $prev['revenue'] ) ),
			array( __( 'Purchases', 'sv-analytics' ), number_format_i18n( $now['purchases'] ), self::delta( $now['purchases'], $prev['purchases'] ) ),
			array( __( 'Enrollments', 'sv-analytics' ), number_format_i18n( $now['enrollments'] ), self::delta( $now['enrollments'], $prev['enrollments'] ) ),
			array( __( 'Lessons completed', 'sv-analytics' ), number_format_i18n( $now['lessons'] ), self::delta( $now['lessons'], $prev['lessons'] ) ),
			array( __( 'Certificates', 'sv-analytics' ), number_format_i18n( $now['certs'] ), self::delta( $now['certs'], $prev['certs'] ) ),
		);
		echo '<div class="sv-ap-cards">';
		foreach ( $cards as $c ) {
			echo '<div class="sv-ap-card"><div class="sv-ap-card-label">' . esc_html( $c[0] ) . '</div><div class="sv-ap-card-value">' . esc_html( $c[1] ) . '</div><div class="sv-ap-card-delta">' . wp_kses_post( $c[2] ) . ' ' . esc_html__( 'vs previous period', 'sv-analytics' ) . '</div></div>';
		}
		echo '</div>';
		$series = Reports::series( $range['start'], $range['end'] );
		echo '<h2>' . esc_html__( 'Pageviews and sessions by day', 'sv-analytics' ) . '</h2>';
		echo self::svg_lines( $series, array( 'pageviews' => '#2271b1', 'sessions' => '#00a32a' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- generated SVG with escaped values.
		echo '<h2>' . esc_html__( 'Revenue by day', 'sv-analytics' ) . '</h2>';
		echo self::svg_bars( $series, 'revenue', '#7c3aed' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	private static function tab_realtime(): void {
		echo '<div class="sv-ap-cards"><div class="sv-ap-card"><div class="sv-ap-card-label">' . esc_html__( 'Active sessions (last 5 min)', 'sv-analytics' ) . '</div><div class="sv-ap-card-value" id="sv-ap-active">–</div></div></div>';
		echo '<h2>' . esc_html__( 'Top pages (last 30 min)', 'sv-analytics' ) . '</h2><div id="sv-ap-rt-pages"></div>';
		echo '<h2>' . esc_html__( 'Live event feed', 'sv-analytics' ) . '</h2><div id="sv-ap-rt-feed"></div>';
		echo '<p class="description">' . esc_html__( 'Refreshes automatically every 10 seconds.', 'sv-analytics' ) . '</p>';
	}

	public static function ajax_realtime(): void {
		check_ajax_referer( 'sv_ap_realtime', 'nonce' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( array(), 403 );
		}
		wp_send_json_success( Reports::realtime() );
	}

	private static function tab_acquisition( array $range ): void {
		echo '<h2>' . esc_html__( 'Sources and campaigns', 'sv-analytics' ) . '</h2>';
		self::table( array( 'Source', 'Medium', 'Campaign', 'Sessions', 'Pageviews' ), array_map(
			static function ( $r ) {
				return array( $r['utm_source'] ?: '(direct)', $r['utm_medium'] ?: '(none)', $r['utm_campaign'] ?: '(none)', $r['sessions'], $r['pageviews'] );
			},
			Reports::sources( $range['start'], $range['end'] )
		) );
		echo '<h2>' . esc_html__( 'Referrers', 'sv-analytics' ) . '</h2>';
		self::table( array( 'Referrer', 'Views' ), array_map(
			static function ( $r ) {
				return array( $r['referrer'], $r['views'] );
			},
			Reports::referrers( $range['start'], $range['end'] )
		) );
		echo '<h2>' . esc_html__( 'Devices', 'sv-analytics' ) . '</h2>';
		self::table( array( 'Device', 'Sessions' ), array_map(
			static function ( $r ) {
				return array( $r['device'] ?: '(unknown)', $r['sessions'] );
			},
			Reports::devices( $range['start'], $range['end'] )
		) );
		echo '<h2>' . esc_html__( 'Countries', 'sv-analytics' ) . '</h2>';
		self::table( array( 'Country', 'Sessions' ), array_map(
			static function ( $r ) {
				return array( $r['country'], $r['sessions'] );
			},
			Reports::countries( $range['start'], $range['end'] )
		) );
	}

	private static function tab_audience( array $range ): void {
		$sizes = Segments::sizes();
		echo '<h2>' . esc_html__( 'Behavioral segments', 'sv-analytics' ) . '</h2>';
		self::table( array( 'Segment', 'People' ), array(
			array( __( 'Visitors (all time tracked)', 'sv-analytics' ), $sizes['visitors'] ),
			array( __( 'New visitors', 'sv-analytics' ), $sizes['new'] ),
			array( __( 'Returning visitors', 'sv-analytics' ), $sizes['returning'] ),
			array( __( 'Engaged learners (3+ lessons / 7 days)', 'sv-analytics' ), $sizes['engaged'] ),
			array( __( 'Buyers', 'sv-analytics' ), $sizes['buyers'] ),
			array( __( 'At-risk / dormant students', 'sv-analytics' ), $sizes['dormant'] ),
			array( __( 'Completers', 'sv-analytics' ), $sizes['completers'] ),
		) );
		echo '<p class="description">' . esc_html__( 'Use the Segment filter above to apply these segments to Overview cards.', 'sv-analytics' ) . '</p>';

		$geo = Reports::geo_breakdown( $range['start'], $range['end'] );
		echo '<h2>' . esc_html__( 'Geography', 'sv-analytics' ) . '</h2>';
		echo '<p class="description">' . esc_html( sprintf( /* translators: %s: geo data source */ __( 'Source: %s. IPs are never stored.', 'sv-analytics' ), (string) get_option( Geo::SOURCE_OPTION, 'Cloudflare headers / local database' ) ) ) . '</p>';
		self::table( array( 'Country', 'Sessions' ), array_map( static fn( $r ) => array( $r['country'], $r['sessions'] ), $geo['countries'] ) );
		self::table( array( 'Country', 'Region / State', 'Sessions' ), array_map( static fn( $r ) => array( $r['country'], $r['region'], $r['sessions'] ), $geo['regions'] ) );
		self::table( array( 'Country', 'Region / State', 'City', 'Sessions' ), array_map( static fn( $r ) => array( $r['country'], $r['region'], $r['city'], $r['sessions'] ), $geo['cities'] ) );

		$tech = Reports::tech_breakdown( $range['start'], $range['end'] );
		echo '<h2>' . esc_html__( 'Devices, browsers, operating systems', 'sv-analytics' ) . '</h2>';
		self::table( array( 'Device', 'Sessions' ), array_map( static fn( $r ) => array( $r['device'] ?: '(unknown)', $r['sessions'] ), $tech['devices'] ) );
		self::table( array( 'Browser', 'Sessions' ), array_map( static fn( $r ) => array( $r['browser'] ?: '(unknown)', $r['sessions'] ), $tech['browsers'] ) );
		self::table( array( 'Operating system', 'Sessions' ), array_map( static fn( $r ) => array( $r['os'] ?: '(unknown)', $r['sessions'] ), $tech['os'] ) );

		echo '<h2>' . esc_html__( 'Student demographics (self-reported)', 'sv-analytics' ) . '</h2>';
		$demo = Demographics::report();
		printf( '<p>%s</p>', esc_html( sprintf( /* translators: 1: students with DOB, 2: total students, 3: students with gender */ __( 'Self-reported by registered students only: age bands from %1$d of %2$d students; gender from %3$d of %2$d students. Anonymous visitors are never profiled or guessed.', 'sv-analytics' ), $demo['with_dob'], $demo['total_students'], $demo['with_gender'] ) ) );
		self::table( array( 'Age band', 'Students' ), array_map( static fn( $k, $v ) => array( $k, $v ), array_keys( $demo['age_bands'] ), array_values( $demo['age_bands'] ) ) );
		$gender_labels = array( 'female' => 'Female', 'male' => 'Male', 'non_binary' => 'Non-binary' );
		self::table( array( 'Gender', 'Students' ), array_map( static fn( $k, $v ) => array( $gender_labels[ $k ] ?? $k, $v ), array_keys( $demo['genders'] ), array_values( $demo['genders'] ) ) );

		echo '<h2>' . esc_html__( 'Audience (Google Signals)', 'sv-analytics' ) . '</h2>';
		$ga4 = GA4_Bridge::demographics( $range['start'], $range['end'] );
		if ( 'not_configured' === $ga4['error'] ) {
			echo '<p>' . esc_html__( 'Connect GA4 to see Google-modeled age/gender aggregates for all visitors (requires Google Signals enabled in GA4; Google applies data thresholds). Setup:', 'sv-analytics' ) . '</p>';
			echo '<ol><li>' . esc_html__( 'In Google Cloud, create a service account and download its JSON key.', 'sv-analytics' ) . '</li><li>' . esc_html__( 'In GA4 Admin > Property Access Management, add the service-account email as Viewer.', 'sv-analytics' ) . '</li><li>' . esc_html__( 'Enter the numeric GA4 Property ID and upload the JSON key below. The key is stored in a web-denied folder and never displayed.', 'sv-analytics' ) . '</li></ol>';
		} elseif ( '' !== $ga4['error'] ) {
			echo '<p class="sv-ap-down">' . esc_html( sprintf( /* translators: %s: error */ __( 'GA4 bridge error: %s', 'sv-analytics' ), $ga4['error'] ) ) . '</p>';
		} else {
			echo '<p class="description">' . esc_html__( 'Google-modeled aggregates (Google Signals), subject to Google data thresholds. Not first-party data.', 'sv-analytics' ) . '</p>';
			self::table( array( 'Age bracket (Google)', 'Active users' ), array_map( static fn( $r ) => array( $r['label'], $r['users'] ), $ga4['age'] ) );
			self::table( array( 'Gender (Google)', 'Active users' ), array_map( static fn( $r ) => array( $r['label'], $r['users'] ), $ga4['gender'] ) );
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="sv_ap_ga4_save" />';
		wp_nonce_field( 'sv_ap_ga4_save' );
		printf( '<label>%s <input type="text" name="ga4_property_id" value="%s" class="regular-text" placeholder="123456789" /></label> ', esc_html__( 'GA4 Property ID', 'sv-analytics' ), esc_attr( GA4_Bridge::property_id() ) );
		submit_button( __( 'Save property ID', 'sv-analytics' ), 'secondary', '', false );
		echo '</form>';
		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="sv_ap_ga4_upload" />';
		wp_nonce_field( 'sv_ap_ga4_upload' );
		printf( '<label>%s <input type="file" name="ga4_key" accept=".json,application/json" /></label> ', esc_html__( 'Service-account JSON key', 'sv-analytics' ) );
		submit_button( __( 'Upload key', 'sv-analytics' ), 'secondary', '', false );
		if ( GA4_Bridge::is_configured() ) {
			echo ' <span class="sv-ap-up">' . esc_html__( 'Key stored.', 'sv-analytics' ) . '</span>';
		}
		echo '</form>';
	}

	private static function tab_content( array $range ): void {
		echo '<h2>' . esc_html__( 'Page performance', 'sv-analytics' ) . '</h2>';
		self::table( array( 'Page', 'Views', 'Unique visitors', 'Avg time (s)', 'Exit rate', 'Reached checkout' ), array_map(
			static function ( $r ) {
				return array( $r['page_url'], $r['views'], $r['uniques'], $r['avg_seconds'], $r['exit_rate'] . '%', $r['conv_rate'] . '%' );
			},
			Reports::page_performance( $range['start'], $range['end'] )
		) );
		echo '<p class="description">' . esc_html__( 'Avg time = time to the next event in the same session (capped at 30 min). Reached checkout = share of sessions viewing the page that also started checkout.', 'sv-analytics' ) . '</p>';

		echo '<h2>' . esc_html__( 'Top clicked elements', 'sv-analytics' ) . '</h2>';
		self::table( array( 'Page', 'Element', 'Text', 'Clicks' ), array_map(
			static fn( $r ) => array( $r['page_url'], $r['el'], $r['txt'], $r['clicks'] ),
			Reports::top_clicked_elements( $range['start'], $range['end'] )
		) );

		echo '<h2>' . esc_html__( 'Click heatmap', 'sv-analytics' ) . '</h2>';
		$pages = Reports::top_pages( $range['start'], $range['end'], 10 );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page selector.
		$heat_page = isset( $_GET['heat'] ) ? esc_url_raw( wp_unslash( $_GET['heat'] ) ) : ( $pages[0]['page_url'] ?? '' );
		echo '<form method="get"><input type="hidden" name="page" value="sv-analytics-pro" /><input type="hidden" name="tab" value="content" /><select name="heat">';
		foreach ( $pages as $p ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $p['page_url'] ), selected( $heat_page, $p['page_url'], false ), esc_html( $p['page_url'] ) );
		}
		echo '</select> ';
		submit_button( __( 'Show heatmap', 'sv-analytics' ), 'secondary', '', false );
		echo '</form>';
		if ( '' !== $heat_page ) {
			$heat = Reports::heatmap( $range['start'], $range['end'], $heat_page );
			echo '<div class="sv-ap-heat" role="img" aria-label="' . esc_attr__( 'Click density grid', 'sv-analytics' ) . '">';
			for ( $y = 0; $y < 50; $y++ ) {
				echo '<div class="sv-ap-heat-row">';
				for ( $x = 0; $x < 25; $x++ ) {
					$n = $heat['grid'][ $y ][ $x ] ?? 0;
					$a = $heat['max'] > 0 ? round( $n / $heat['max'], 2 ) : 0;
					printf( '<span class="sv-ap-heat-cell" style="background:rgba(214,54,56,%s)" title="%s"></span>', esc_attr( $a ), esc_attr( $n . ' clicks' ) );
				}
				echo '</div>';
			}
			echo '</div><p class="description">' . esc_html__( 'Each cell = 4% of page width × 2% of page height. Darker = more clicks. Coordinates are normalized, so the grid maps onto any screen size.', 'sv-analytics' ) . '</p>';
		}

		echo '<h2>' . esc_html__( 'Rage clicks (frustration signals)', 'sv-analytics' ) . '</h2>';
		self::table( array( 'Page', 'Element', 'Text', 'Rage bursts' ), array_map(
			static fn( $r ) => array( $r['page_url'], $r['el'], $r['txt'], $r['n'] ),
			Reports::click_alerts( $range['start'], $range['end'], 'rage_click' )
		) );
		echo '<h2>' . esc_html__( 'Dead clicks (non-interactive elements)', 'sv-analytics' ) . '</h2>';
		self::table( array( 'Page', 'Element', 'Text', 'Clicks' ), array_map(
			static fn( $r ) => array( $r['page_url'], $r['el'], $r['txt'], $r['n'] ),
			Reports::click_alerts( $range['start'], $range['end'], 'dead_click' )
		) );

		echo '<h2>' . esc_html__( 'Exit pages', 'sv-analytics' ) . '</h2>';
		self::table( array( 'Page', 'Exits' ), array_map(
			static fn( $r ) => array( $r['exit_url'], $r['exits'] ),
			Reports::exit_pages( $range['start'], $range['end'] )
		) );
		echo '<h2>' . esc_html__( 'Top click paths (session page sequences)', 'sv-analytics' ) . '</h2>';
		self::table( array( 'Path', 'Sessions' ), array_map(
			static fn( $r ) => array( $r['path'], $r['sessions'] ),
			Reports::click_paths( $range['start'], $range['end'] )
		) );

		echo '<h2>' . esc_html__( 'Courses: views to enrollments', 'sv-analytics' ) . '</h2>';
		self::table( array( 'Course', 'Views', 'Enrollments', 'View→Enroll %', 'Lessons done', 'Certificates' ), array_map(
			static function ( $r ) {
				$rate = $r['views'] > 0 ? round( $r['enrollments'] / $r['views'] * 100, 1 ) . '%' : '–';
				return array( $r['course_name'], $r['views'], $r['enrollments'], $rate, $r['lessons'], $r['certs'] );
			},
			Reports::course_funnel( $range['start'], $range['end'] )
		) );
	}

	private static function tab_advisor(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- status flag only.
		$status = isset( $_GET['advisor'] ) ? sanitize_key( wp_unslash( $_GET['advisor'] ) ) : '';
		if ( 'error' === $status ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Advisor run failed. Check the LMS AI settings (provider and key).', 'sv-analytics' ) . '</p></div>';
		} elseif ( 'done' === $status ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Advisor report updated.', 'sv-analytics' ) . '</p></div>';
		} elseif ( 'drafted' === $status ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Re-engagement draft created below. Nothing was sent.', 'sv-analytics' ) . '</p></div>';
		}
		echo '<p class="description">' . esc_html__( 'AI-generated advice from aggregated analytics numbers only (no personal data leaves this server except aggregates sent to your configured AI provider). Review before acting. Runs automatically every Monday for the weekly growth report.', 'sv-analytics' ) . '</p>';
		if ( ! Advisor::is_available() ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'AI provider not configured. Set the provider and API key in the LMS AI settings (Advanced → AI Studio), then return here.', 'sv-analytics' ) . '</p></div>';
			return;
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline"><input type="hidden" name="action" value="sv_ap_advisor_run" />';
		wp_nonce_field( 'sv_ap_advisor_run' );
		submit_button( __( 'Run advisor now', 'sv-analytics' ), 'primary', '', false );
		echo '</form> ';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline"><input type="hidden" name="action" value="sv_ap_advisor_draft" />';
		wp_nonce_field( 'sv_ap_advisor_draft' );
		submit_button( __( 'Draft re-engagement email (dormant students)', 'sv-analytics' ), 'secondary', '', false );
		echo '</form>';

		$report = Advisor::last_report();
		if ( $report ) {
			echo '<h2>' . esc_html__( 'Latest advisor report', 'sv-analytics' ) . '</h2>';
			printf( '<p class="description">%s · %s</p>', esc_html( $report['generated_at'] ), esc_html( $report['period'] ) );
			echo '<div class="sv-ap-advisor">' . wp_kses_post( nl2br( esc_html( $report['text'] ) ) ) . '</div>';
		} else {
			echo '<p>' . esc_html__( 'No report yet. Run the advisor to generate the first one.', 'sv-analytics' ) . '</p>';
		}
		$draft = get_option( Advisor::DRAFT_OPTION );
		if ( is_array( $draft ) && ! empty( $draft['text'] ) ) {
			echo '<h2>' . esc_html__( 'Draft re-engagement email (not sent)', 'sv-analytics' ) . '</h2>';
			printf( '<p class="description">%s · %s</p>', esc_html( $draft['created_at'] ), esc_html( sprintf( /* translators: %d: student count */ __( 'Audience: %d dormant students', 'sv-analytics' ), (int) $draft['audience'] ) ) );
			echo '<textarea readonly rows="12" class="large-text">' . esc_textarea( $draft['text'] ) . '</textarea>';
			echo '<p class="description">' . esc_html__( 'Review and edit before any send. This tool never sends email.', 'sv-analytics' ) . '</p>';
		}
	}

	private static function tab_funnel( array $range ): void {
		$steps = Reports::funnel( $range['start'], $range['end'] );
		$first = max( 1, (int) reset( $steps ) );
		echo '<h2>' . esc_html__( 'Course funnel', 'sv-analytics' ) . '</h2><div class="sv-ap-funnel">';
		$prev = null;
		foreach ( $steps as $label => $count ) {
			$pct   = round( $count / $first * 100, 1 );
			$drop  = null !== $prev && $prev > 0 ? round( ( 1 - $count / $prev ) * 100, 1 ) : null;
			printf( '<div class="sv-ap-funnel-row"><span class="sv-ap-funnel-label">%s</span><span class="sv-ap-funnel-bar" style="width:%s%%"></span><span class="sv-ap-funnel-num">%s (%s%%)%s</span></div>', esc_html( $label ), esc_attr( max( 2, $pct ) ), esc_html( number_format_i18n( $count ) ), esc_html( $pct ), null !== $drop ? ' <span class="sv-ap-down">−' . esc_html( $drop ) . '%</span>' : '' );
			$prev = $count;
		}
		echo '</div><p class="description">' . esc_html__( 'View and checkout steps count distinct sessions; purchase onward counts orders/enrollments. First lesson counts each student\'s first completed lesson per course in the period.', 'sv-analytics' ) . '</p>';
	}

	private static function tab_learning( array $range ): void {
		$data = Reports::learning( $range['start'], $range['end'] );
		echo '<div class="sv-ap-cards"><div class="sv-ap-card"><div class="sv-ap-card-label">' . esc_html__( 'Dormant students (enrolled, no lesson in 30 days)', 'sv-analytics' ) . '</div><div class="sv-ap-card-value">' . esc_html( number_format_i18n( $data['dormant'] ) ) . '</div></div></div>';
		echo '<h2>' . esc_html__( 'Course completion', 'sv-analytics' ) . '</h2>';
		self::table( array( 'Course', 'Enrolled', 'Completed', 'Completion %', 'Lessons done (all time)' ), array_map(
			static function ( $r ) {
				return array( $r['course_name'], $r['enrolled'], $r['completed'], $r['rate'] . '%', $r['lessons_done'] );
			},
			$data['courses']
		) );
		echo '<h2>' . esc_html__( 'Lessons completed by day', 'sv-analytics' ) . '</h2>';
		echo self::svg_bars( $data['trend'], 'lessons_completed', '#2271b1' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	private static function tab_revenue( array $range ): void {
		$data = Reports::revenue_breakdown( $range['start'], $range['end'] );
		echo '<div class="sv-ap-cards"><div class="sv-ap-card"><div class="sv-ap-card-label">' . esc_html__( 'Refunds', 'sv-analytics' ) . '</div><div class="sv-ap-card-value">' . esc_html( number_format_i18n( (int) ( $data['refunds']['n'] ?? 0 ) ) ) . '</div><div class="sv-ap-card-delta">' . esc_html( number_format_i18n( (float) ( $data['refunds']['amount'] ?? 0 ), 2 ) ) . '</div></div></div>';
		echo '<h2>' . esc_html__( 'Revenue by currency', 'sv-analytics' ) . '</h2>';
		self::table( array( 'Currency', 'Orders', 'Revenue' ), array_map(
			static function ( $r ) {
				return array( $r['currency'] ?: '(unknown)', $r['orders'], number_format_i18n( (float) $r['revenue'], 2 ) );
			},
			$data['currency']
		) );
		echo '<h2>' . esc_html__( 'Revenue by gateway', 'sv-analytics' ) . '</h2>';
		self::table( array( 'Gateway', 'Orders', 'Revenue' ), array_map(
			static function ( $r ) {
				return array( $r['gateway'] ?: '(unknown)', $r['orders'], number_format_i18n( (float) $r['revenue'], 2 ) );
			},
			$data['gateway']
		) );
		echo '<h2>' . esc_html__( 'Revenue by course', 'sv-analytics' ) . '</h2>';
		self::table( array( 'Course', 'Enrollments', 'Certificates' ), array_map(
			static function ( $r ) {
				return array( $r['course_name'], $r['enrollments'], $r['certs'] );
			},
			Reports::course_funnel( $range['start'], $range['end'] )
		) );
		echo '<p class="description">' . esc_html__( 'Course revenue attribution: purchase events store per-item course IDs; use CSV export of the Revenue report for order-level detail.', 'sv-analytics' ) . '</p>';
	}

	private static function table( array $heads, array $rows ): void {
		echo '<table class="widefat striped sv-ap-table"><thead><tr>';
		foreach ( $heads as $h ) {
			echo '<th>' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="' . count( $heads ) . '">' . esc_html__( 'No data yet for this period.', 'sv-analytics' ) . '</td></tr>';
		}
		foreach ( $rows as $r ) {
			echo '<tr>';
			foreach ( $r as $cell ) {
				echo '<td>' . esc_html( (string) $cell ) . '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	private static function svg_lines( array $series, array $keys ): string {
		if ( ! $series ) {
			return '<p>' . esc_html__( 'No data yet.', 'sv-analytics' ) . '</p>';
		}
		$w = 900; $h = 220; $pad = 30;
		$max = 1.0;
		foreach ( $series as $row ) {
			foreach ( array_keys( $keys ) as $k ) {
				$max = max( $max, (float) ( $row[ $k ] ?? 0 ) );
			}
		}
		$n = count( $series );
		$svg = '<svg viewBox="0 0 ' . $w . ' ' . $h . '" class="sv-ap-chart" role="img">';
		$svg .= '<line x1="' . $pad . '" y1="' . ( $h - $pad ) . '" x2="' . ( $w - 10 ) . '" y2="' . ( $h - $pad ) . '" stroke="#c3c4c7" />';
		foreach ( $keys as $k => $color ) {
			$pts = array();
			foreach ( $series as $i => $row ) {
				$x = $pad + ( $n > 1 ? $i * ( $w - $pad - 10 ) / ( $n - 1 ) : 0 );
				$y = $h - $pad - ( (float) ( $row[ $k ] ?? 0 ) / $max ) * ( $h - $pad * 2 );
				$pts[] = round( $x, 1 ) . ',' . round( $y, 1 );
			}
			$svg .= '<polyline fill="none" stroke="' . esc_attr( $color ) . '" stroke-width="2" points="' . esc_attr( implode( ' ', $pts ) ) . '" />';
		}
		$svg .= '<text x="' . $pad . '" y="16" font-size="11" fill="#50575e">max ' . esc_html( number_format_i18n( $max ) ) . '</text>';
		$svg .= '<text x="' . $pad . '" y="' . ( $h - 8 ) . '" font-size="11" fill="#50575e">' . esc_html( $series[0]['date'] ) . '</text>';
		$svg .= '<text x="' . ( $w - 90 ) . '" y="' . ( $h - 8 ) . '" font-size="11" fill="#50575e">' . esc_html( $series[ $n - 1 ]['date'] ) . '</text>';
		return $svg . '</svg>';
	}

	private static function svg_bars( array $series, string $key, string $color ): string {
		if ( ! $series ) {
			return '<p>' . esc_html__( 'No data yet.', 'sv-analytics' ) . '</p>';
		}
		$w = 900; $h = 200; $pad = 30;
		$max = 1.0;
		foreach ( $series as $row ) {
			$max = max( $max, (float) ( $row[ $key ] ?? 0 ) );
		}
		$n  = count( $series );
		$bw = max( 2, ( $w - $pad - 10 ) / $n - 2 );
		$svg = '<svg viewBox="0 0 ' . $w . ' ' . $h . '" class="sv-ap-chart" role="img">';
		foreach ( $series as $i => $row ) {
			$v = (float) ( $row[ $key ] ?? 0 );
			$bh = ( $v / $max ) * ( $h - $pad * 2 );
			$x  = $pad + $i * ( $bw + 2 );
			$y  = $h - $pad - $bh;
			$svg .= '<rect x="' . round( $x, 1 ) . '" y="' . round( $y, 1 ) . '" width="' . round( $bw, 1 ) . '" height="' . round( $bh, 1 ) . '" fill="' . esc_attr( $color ) . '"><title>' . esc_html( $row['date'] . ': ' . number_format_i18n( $v, 2 ) ) . '</title></rect>';
		}
		$svg .= '<line x1="' . $pad . '" y1="' . ( $h - $pad ) . '" x2="' . ( $w - 10 ) . '" y2="' . ( $h - $pad ) . '" stroke="#c3c4c7" />';
		return $svg . '</svg>';
	}

	public static function export(): void {
		if ( ! current_user_can( self::CAP ) || ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'sv_ap_export' ) ) {
			wp_die( esc_html__( 'Export not allowed.', 'sv-analytics' ) );
		}
		$report = isset( $_GET['report'] ) ? sanitize_key( wp_unslash( $_GET['report'] ) ) : 'overview';
		$range  = Reports::range();
		$rows   = array();
		switch ( $report ) {
			case 'acquisition':
				$rows[] = array( 'source', 'medium', 'campaign', 'sessions', 'pageviews' );
				foreach ( Reports::sources( $range['start'], $range['end'] ) as $r ) {
					$rows[] = array( $r['utm_source'], $r['utm_medium'], $r['utm_campaign'], $r['sessions'], $r['pageviews'] );
				}
				break;
			case 'content':
				$rows[] = array( 'page_url', 'views', 'unique_visitors', 'avg_seconds', 'exit_rate_pct', 'reached_checkout_pct' );
				foreach ( Reports::page_performance( $range['start'], $range['end'], 200 ) as $r ) {
					$rows[] = array( $r['page_url'], $r['views'], $r['uniques'], $r['avg_seconds'], $r['exit_rate'], $r['conv_rate'] );
				}
				break;
			case 'audience':
				$rows[] = array( 'country', 'region', 'city', 'sessions' );
				foreach ( Reports::geo_breakdown( $range['start'], $range['end'] )['cities'] as $r ) {
					$rows[] = array( $r['country'], $r['region'], $r['city'], $r['sessions'] );
				}
				break;
			case 'funnel':
				$rows[] = array( 'step', 'count' );
				foreach ( Reports::funnel( $range['start'], $range['end'] ) as $k => $v ) {
					$rows[] = array( $k, $v );
				}
				break;
			case 'learning':
				$rows[] = array( 'course', 'enrolled', 'completed', 'completion_rate', 'lessons_done' );
				foreach ( Reports::learning( $range['start'], $range['end'] )['courses'] as $r ) {
					$rows[] = array( $r['course_name'], $r['enrolled'], $r['completed'], $r['rate'], $r['lessons_done'] );
				}
				break;
			case 'revenue':
				$rows[] = array( 'currency', 'orders', 'revenue' );
				foreach ( Reports::revenue_breakdown( $range['start'], $range['end'] )['currency'] as $r ) {
					$rows[] = array( $r['currency'], $r['orders'], $r['revenue'] );
				}
				break;
			default:
				$rows[] = array( 'date', 'pageviews', 'sessions', 'users', 'revenue', 'enrollments', 'lessons_completed' );
				foreach ( Reports::series( $range['start'], $range['end'] ) as $r ) {
					$rows[] = array( $r['date'], $r['pageviews'], $r['sessions'], $r['users'], $r['revenue'], $r['enrollments'], $r['lessons_completed'] );
				}
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=analytics-pro-' . $report . '-' . gmdate( 'Y-m-d' ) . '.csv' );
		$out = fopen( 'php://output', 'w' );
		foreach ( $rows as $r ) {
			fputcsv( $out, $r );
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- CSV stream.
		exit;
	}
}
