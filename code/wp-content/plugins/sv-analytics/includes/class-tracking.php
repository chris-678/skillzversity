<?php
/**
 * Frontend tracking: gtag.js loader, click/download events,
 * WooCommerce purchase and LMS enrollment events. Vanilla JS only, no jQuery.
 *
 * @package Skillzversity\Analytics
 */

namespace Skillzversity\Analytics;

defined( 'ABSPATH' ) || exit;

final class Tracking {

	public static function init(): void {
		add_action( 'wp_head', array( self::class, 'loader' ), 5 );
		add_action( 'wp_footer', array( self::class, 'events' ), 20 );
		add_filter( 'query_vars', array( self::class, 'query_vars' ) );
	}

	/** @param string[] $vars Public query vars. @return string[] */
	public static function query_vars( array $vars ): array {
		$vars[] = 'sv_enrolled';
		$vars[] = 'sv_course_id';
		return $vars;
	}

	/** gtag.js loader + config. page_view is automatic via the config call. */
	public static function loader(): void {
		if ( ! should_load() ) {
			return;
		}
		$id = measurement_id();
		/**
		 * Filter the gtag config object.
		 *
		 * @param array $config gtag('config', ...) parameters.
		 */
		$config = (array) apply_filters(
			'sv_analytics_config',
			array(
				'anonymize_ip'   => true, // GA4 default; set explicitly for clarity.
				'send_page_view' => true,
			)
		);

		printf( '<script async src="%s"></script>' . "\n", esc_url( 'https://www.googletagmanager.com/gtag/js?id=' . rawurlencode( $id ) ) );
		$js = 'window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}'
			. "gtag('js',new Date());"
			. 'gtag(' . wp_json_encode( 'config' ) . ',' . wp_json_encode( $id ) . ',' . wp_json_encode( $config ) . ');';
		self::inline_script( $js );
	}

	/** Click/download listeners plus one-shot purchase/enrollment events. */
	public static function events(): void {
		if ( ! should_load() ) {
			return;
		}
		$js = '';

		if ( settings( 'outbound_tracking' ) || settings( 'download_tracking' ) ) {
			/** @var string[] $extensions Filter: sv_analytics_download_extensions. */
			$extensions = (array) apply_filters(
				'sv_analytics_download_extensions',
				array( 'pdf', 'zip', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'csv', 'mp3', 'mp4', 'mov', 'epub' )
			);
			$js .= '(function(){var ext=' . wp_json_encode( array_values( array_map( 'strtolower', $extensions ) ) ) . ';'
				. 'var trackOut=' . ( settings( 'outbound_tracking' ) ? 'true' : 'false' ) . ';'
				. 'var trackDl=' . ( settings( 'download_tracking' ) ? 'true' : 'false' ) . ';'
				. "document.addEventListener('click',function(e){var a=e.target.closest?e.target.closest('a[href]'):null;if(!a)return;"
				. 'var url;try{url=new URL(a.href,window.location.href);}catch(err){return;}'
				. "var path=url.pathname.toLowerCase();var extn=path.indexOf('.')>-1?path.split('.').pop():'';"
				. "var text=(a.textContent||'').trim().slice(0,100);"
				. "if(trackDl&&ext.indexOf(extn)>-1){gtag('event','file_download',{file_name:path.split('/').pop(),file_extension:extn,link_url:url.href,link_text:text});return;}"
				. "if(trackOut&&url.hostname&&url.hostname!==window.location.hostname){gtag('event','outbound_click',{link_url:url.href,link_domain:url.hostname,link_text:text});}"
				. '},{passive:true});})();';
		}

		$purchase = settings( 'purchase_tracking' ) ? self::purchase_data() : null;
		if ( null !== $purchase ) {
			$js .= "gtag('event','purchase'," . wp_json_encode( $purchase ) . ');';
		}

		$enrollment = settings( 'enrollment_tracking' ) ? self::enrollment_data() : null;
		if ( null !== $enrollment ) {
			$js .= "gtag('event','enrollment_success'," . wp_json_encode( $enrollment ) . ');';
		}

		if ( '' !== $js ) {
			self::inline_script( $js );
		}
	}

	/**
	 * GA4 purchase payload on the WooCommerce order-received page, or null.
	 * Defensive: every WooCommerce call is guarded, so the plugin works without Woo.
	 * Filter: sv_analytics_purchase_data.
	 *
	 * @return array<string,mixed>|null
	 */
	private static function purchase_data(): ?array {
		if ( ! function_exists( 'is_order_received_page' ) || ! is_order_received_page() || ! function_exists( 'wc_get_order' ) ) {
			return null;
		}
		$order_id = absint( get_query_var( 'order-received' ) );
		if ( $order_id <= 0 ) {
			return null;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order || ! is_object( $order ) || ! method_exists( $order, 'get_total' ) ) {
			return null;
		}
		// Fire once per order: a refresh of the thank-you page must not double-count.
		if ( method_exists( $order, 'get_meta' ) && '1' === (string) $order->get_meta( '_sv_analytics_purchase_tracked' ) ) {
			return null;
		}

		$items = array();
		if ( method_exists( $order, 'get_items' ) ) {
			foreach ( (array) $order->get_items() as $item ) {
				if ( ! is_object( $item ) || ! method_exists( $item, 'get_name' ) ) {
					continue;
				}
				$qty   = method_exists( $item, 'get_quantity' ) ? max( 1, (int) $item->get_quantity() ) : 1;
				$total = method_exists( $item, 'get_total' ) ? (float) $item->get_total() : 0.0;
				$items[] = array(
					'item_id'   => method_exists( $item, 'get_product_id' ) ? (string) $item->get_product_id() : '',
					'item_name' => (string) $item->get_name(),
					'price'     => $qty > 0 ? round( $total / $qty, 2 ) : $total,
					'quantity'  => $qty,
				);
			}
		}

		$data = array(
			'transaction_id' => method_exists( $order, 'get_order_number' ) ? (string) $order->get_order_number() : (string) $order_id,
			'value'          => (float) $order->get_total(),
			'currency'       => method_exists( $order, 'get_currency' ) ? (string) $order->get_currency() : 'USD',
			'tax'            => method_exists( $order, 'get_total_tax' ) ? (float) $order->get_total_tax() : 0.0,
			'shipping'       => method_exists( $order, 'get_shipping_total' ) ? (float) $order->get_shipping_total() : 0.0,
			'items'          => $items,
		);
		/** @param array $data GA4 purchase event parameters. */
		$data = (array) apply_filters( 'sv_analytics_purchase_data', $data, $order );

		if ( method_exists( $order, 'update_meta_data' ) && method_exists( $order, 'save' ) ) {
			$order->update_meta_data( '_sv_analytics_purchase_tracked', '1' );
			$order->save();
		}
		return $data;
	}

	/**
	 * Enrollment payload when ?sv_enrolled=… is present, or null.
	 * sv_enrolled may be "1" or a course ID; sv_course_id is also honoured.
	 * Filter: sv_analytics_enrollment_data.
	 *
	 * @return array<string,mixed>|null
	 */
	private static function enrollment_data(): ?array {
		$raw = get_query_var( 'sv_enrolled' );
		if ( '' === (string) $raw && ! isset( $_GET['sv_enrolled'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- read-only analytics flag.
			return null;
		}
		if ( '' === (string) $raw && isset( $_GET['sv_enrolled'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$raw = sanitize_text_field( wp_unslash( $_GET['sv_enrolled'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
		}
		if ( '' === (string) $raw || '0' === (string) $raw ) {
			return null;
		}

		$course_id = absint( get_query_var( 'sv_course_id' ) );
		if ( $course_id <= 0 && is_numeric( $raw ) && (int) $raw > 1 ) {
			$course_id = (int) $raw;
		}
		$data = array( 'method' => 'sv_lms' );
		if ( $course_id > 0 ) {
			$data['course_id'] = (string) $course_id;
			$title = get_the_title( $course_id );
			if ( '' !== $title ) {
				$data['course_name'] = $title;
				$data['items']       = array( array( 'item_id' => (string) $course_id, 'item_name' => $title ) );
			}
		}
		/** @param array $data GA4 enrollment_success event parameters. */
		return (array) apply_filters( 'sv_analytics_enrollment_data', $data, $course_id );
	}

	private static function inline_script( string $js ): void {
		if ( function_exists( 'wp_print_inline_script_tag' ) ) {
			wp_print_inline_script_tag( $js );
		} else {
			echo '<script>' . $js . '</script>' . "\n"; // phpcs:ignore -- JSON-encoded values only.
		}
	}
}
