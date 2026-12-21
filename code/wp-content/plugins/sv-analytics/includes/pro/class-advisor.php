<?php
/**
 * Analytics Pro AI Growth Advisor. Uses the LMS AI provider (SV_AI) with
 * its existing key/settings — no new credentials. Only aggregated numbers
 * are sent to the model, never raw personal data. Output is advice for
 * human approval; nothing is auto-sent.
 *
 * @package Skillzversity\Analytics
 */

namespace Skillzversity\Analytics\Pro;

defined( 'ABSPATH' ) || exit;

final class Advisor {

	const REPORT_OPTION = 'sv_ap_advisor_report';
	const DRAFT_OPTION  = 'sv_ap_advisor_draft_email';
	const TASKS_OPTION  = 'sv_ap_advisor_tasks';

	public static function init(): void {
		add_action( 'sv_ap_advisor_weekly', array( self::class, 'run_weekly' ) );
		add_action( 'admin_post_sv_ap_advisor_run', array( self::class, 'handle_run' ) );
		add_action( 'admin_post_sv_ap_advisor_draft', array( self::class, 'handle_draft' ) );
		if ( ! wp_next_scheduled( 'sv_ap_advisor_weekly' ) ) {
			$next_monday = strtotime( 'next Monday 08:00', current_time( 'timestamp' ) ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested -- site-local scheduling.
			wp_schedule_event( $next_monday, 'weekly', 'sv_ap_advisor_weekly' );
		}
	}

	public static function is_available(): bool {
		return class_exists( 'SV_AI' ) && \SV_AI::is_available();
	}

	/** Aggregated, PII-free numbers payload for the model. */
	public static function payload(): array {
		$range = Reports::range();
		$now   = Reports::totals( $range['start'], $range['end'] );
		$prev  = Reports::totals( $range['prev_start'], $range['prev_end'] );
		$learn = Reports::learning( $range['start'], $range['end'] );
		return array(
			'period'        => $range['label'],
			'overview'      => $now,
			'previous'      => $prev,
			'funnel'        => Reports::funnel( $range['start'], $range['end'] ),
			'courses'       => array_slice( Reports::course_funnel( $range['start'], $range['end'] ), 0, 10 ),
			'learning'      => array(
				'dormant_students' => $learn['dormant'],
				'courses'          => array_slice( $learn['courses'], 0, 10 ),
			),
			'top_sources'   => array_slice( Reports::sources( $range['start'], $range['end'] ), 0, 8 ),
			'top_countries' => array_slice( Reports::countries( $range['start'], $range['end'] ), 0, 8 ),
			'revenue'       => Reports::revenue_breakdown( $range['start'], $range['end'] ),
			'segments'      => Segments::sizes(),
			'rage_clicks'   => Reports::click_alerts( $range['start'], $range['end'], 'rage_click' ),
			'dead_clicks'   => Reports::click_alerts( $range['start'], $range['end'], 'dead_click' ),
		);
	}

	/** Run the advisor now. Returns stored report array or WP_Error. */
	public static function run(): array|\WP_Error {
		if ( ! self::is_available() ) {
			return new \WP_Error( 'sv_ap_ai_unavailable', __( 'AI provider is not configured in the LMS AI settings.', 'sv-analytics' ) );
		}
		$payload = self::payload();
		$prompt  = "You are a growth analyst for Skillzversity, an online learning business selling AI/data career courses. "
			. "Analyze ONLY the aggregated analytics JSON below. Do not invent numbers. Every claim must cite a number from the data.\n\n"
			. "Produce exactly these sections:\n"
			. "INSIGHTS: the top 5 insights, each one sentence with its evidence numbers.\n"
			. "ACTIONS: concrete recommended actions ranked by expected impact, each with the evidence and a rough expected effect.\n"
			. "WATCH: 2-3 risks or anomalies to watch next week.\n\n"
			. 'DATA: ' . wp_json_encode( $payload );
		$result = \SV_AI::complete( $prompt, 'Be specific, numeric and brief. Plain language. No hype.' );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$report = array(
			'generated_at' => current_time( 'mysql' ),
			'period'       => $payload['period'],
			'text'         => (string) $result,
			'payload'      => $payload,
		);
		update_option( self::REPORT_OPTION, $report, false );
		return $report;
	}

	public static function run_weekly(): void {
		self::run();
	}

	public static function last_report(): ?array {
		$report = get_option( self::REPORT_OPTION );
		return is_array( $report ) ? $report : null;
	}

	/** Draft a re-engagement email for dormant students. Never sends. */
	public static function draft_reengagement(): string|\WP_Error {
		if ( ! self::is_available() ) {
			return new \WP_Error( 'sv_ap_ai_unavailable', __( 'AI provider is not configured.', 'sv-analytics' ) );
		}
		$dormant = Segments::sizes()['dormant'];
		$prompt  = "Write a short, warm re-engagement email (subject + body, under 150 words) for {$dormant} Skillzversity students who enrolled but have not completed a lesson in 30+ days. "
			. 'Tone: encouraging mentor, no guilt, one clear next step (resume your next lesson). Include a plain-text unsubscribe line placeholder [Unsubscribe]. Do not invent offers or discounts.';
		$result = \SV_AI::complete( $prompt, 'Plain language, short sentences.' );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		update_option( self::DRAFT_OPTION, array( 'text' => (string) $result, 'created_at' => current_time( 'mysql' ), 'audience' => $dormant ), false );
		return (string) $result;
	}

	public static function handle_run(): void {
		if ( ! current_user_can( Dashboard_Pro::CAP ) || ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'sv_ap_advisor_run' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'sv-analytics' ) );
		}
		$result = self::run();
		$status = is_wp_error( $result ) ? 'error' : 'done';
		wp_safe_redirect( admin_url( 'admin.php?page=sv-analytics-pro&tab=advisor&advisor=' . $status ) );
		exit;
	}

	public static function handle_draft(): void {
		if ( ! current_user_can( Dashboard_Pro::CAP ) || ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'sv_ap_advisor_draft' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'sv-analytics' ) );
		}
		$result = self::draft_reengagement();
		$status = is_wp_error( $result ) ? 'error' : 'drafted';
		wp_safe_redirect( admin_url( 'admin.php?page=sv-analytics-pro&tab=advisor&advisor=' . $status ) );
		exit;
	}
}
