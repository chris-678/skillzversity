<?php
/**
 * Skillzversity LMS — commerce settings layer.
 *
 * Renders and enforces the Monetization settings tabs (Payment Methods,
 * Taxes, Subscriptions plans, Checkout) on top of the unified settings
 * store in SV_Settings:
 *
 *  - Payment gateways are read/written directly against the real
 *    WooCommerce gateway options (Paystack, WooPayments/Stripe, BACS).
 *    Secrets are never persisted into sv_lms_settings and never rendered;
 *    a blank secret field keeps the saved value.
 *  - Tax rates are managed through the WooCommerce tax engine
 *    (WC_Tax::_insert_tax_rate / _delete_tax_rate) via AJAX.
 *  - WooCommerce store options (currency, checkout, taxes, coupons …)
 *    are synced in sv_settings_after_save, but only for keys whose value
 *    actually changed, so an unrelated tab save never flips store
 *    behaviour based on stale stored values.
 *  - Checkout behaviour (required phone, success/failure pages) and
 *    order invoices are enforced with WooCommerce hooks.
 *
 * Subscription enforcement (cancel / early renewal / membership-only /
 * free plans) lives in SV_P2_Subscriptions; instructor fees and
 * withdrawal methods live in SV_P2_Instructors. This class only renders
 * the plan list for the Subscriptions tab.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_Settings_Commerce {

	/**
	 * Sanitized gateway submissions captured during sanitize_custom and
	 * applied to WooCommerce options in after_save. Secrets travel only
	 * through this static — never into the sv_lms_settings option.
	 *
	 * @var array|null
	 */
	private static $pending_gateways = null;

	public static function register() {
		add_filter( 'sv_settings_sanitize_custom', array( __CLASS__, 'sanitize_custom' ), 10, 3 );
		add_action( 'sv_settings_after_save', array( __CLASS__, 'after_save' ), 10, 2 );

		add_action( 'wp_ajax_sv_tax_add', array( __CLASS__, 'ajax_tax_add' ) );
		add_action( 'wp_ajax_sv_tax_delete', array( __CLASS__, 'ajax_tax_delete' ) );

		// Checkout behaviour.
		add_filter( 'woocommerce_checkout_fields', array( __CLASS__, 'checkout_fields' ) );
		add_filter( 'woocommerce_get_checkout_order_received_url', array( __CLASS__, 'order_received_url' ), 10, 2 );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_redirect_success' ) );
		add_filter( 'woocommerce_get_cancel_order_url', array( __CLASS__, 'cancel_order_url' ), 10, 3 );
		add_filter( 'woocommerce_get_cancel_order_url_raw', array( __CLASS__, 'cancel_order_url' ), 10, 3 );

		// Invoices.
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'maybe_set_invoice_number' ), 20, 1 );
		add_action( 'woocommerce_email_after_order_table', array( __CLASS__, 'invoice_email_block' ), 20, 4 );
		add_action( 'woocommerce_order_details_after_order_table', array( __CLASS__, 'invoice_order_details' ), 20, 1 );
	}

	// =====================================================================
	// Rendering (SV_Settings_Render::render_custom delegates here)
	// =====================================================================

	public static function render_custom( $custom, $key, $field, $value ) {
		switch ( $custom ) {
			case 'gateways':
				self::render_gateways();
				break;
			case 'taxrates':
				self::render_taxrates();
				break;
			case 'plans':
				self::render_plans();
				break;
		}
	}

	// ---------------------------------------------------------------------
	// Payment Methods
	// ---------------------------------------------------------------------

	private static function gateway_option( $option ) {
		$opt = get_option( $option, array() );
		return is_array( $opt ) ? $opt : array();
	}

	private static function toggle_row( $name, $label, $desc, $checked ) {
		?>
		<div class="sv-set__row">
			<div class="sv-set__label">
				<span class="sv-set__label-text"><?php echo esc_html( $label ); ?></span>
				<?php if ( '' !== $desc ) : ?><span class="sv-set__desc"><?php echo esc_html( $desc ); ?></span><?php endif; ?>
			</div>
			<div class="sv-set__control">
				<label class="sv-set__toggle">
					<input type="checkbox" name="<?php echo esc_attr( $name ); ?>" value="1" <?php checked( $checked ); ?>>
					<span class="sv-set__toggle-ui" aria-hidden="true"></span>
					<span class="screen-reader-text"><?php echo esc_html( $label ); ?></span>
				</label>
			</div>
		</div>
		<?php
	}

	private static function text_row( $name, $label, $desc, $value, $secret = false ) {
		$has = $secret && '' !== (string) $value;
		?>
		<div class="sv-set__row">
			<div class="sv-set__label">
				<span class="sv-set__label-text"><?php echo esc_html( $label ); ?></span>
				<?php if ( '' !== $desc ) : ?><span class="sv-set__desc"><?php echo esc_html( $desc ); ?></span><?php endif; ?>
			</div>
			<div class="sv-set__control">
				<?php if ( $secret ) : ?>
					<span class="sv-set__secret">
						<input type="password" name="<?php echo esc_attr( $name ); ?>" value="" autocomplete="new-password" placeholder="<?php echo $has ? esc_attr__( '•••••••• (saved — leave blank to keep)', 'skillzversity-lms' ) : esc_attr__( 'Paste secret key', 'skillzversity-lms' ); ?>">
						<?php if ( $has ) : ?><span class="sv-set__saved-badge"><?php esc_html_e( 'Saved', 'skillzversity-lms' ); ?></span><?php endif; ?>
					</span>
				<?php else : ?>
					<input type="text" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" spellcheck="false" autocomplete="off">
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	private static function gateway_head( $title, $desc, $enabled ) {
		?>
		<div class="sv-set__gateway-head">
			<strong><?php echo esc_html( $title ); ?></strong>
			<span class="sv-set__desc"><?php echo esc_html( $desc ); ?></span>
			<span class="<?php echo $enabled ? 'sv-set__saved-badge' : 'sv-set__desc'; ?>"><?php echo $enabled ? esc_html__( 'Enabled', 'skillzversity-lms' ) : esc_html__( 'Disabled', 'skillzversity-lms' ); ?></span>
			<button type="button" class="button" data-gateway-toggle aria-expanded="false"><?php esc_html_e( 'Configure', 'skillzversity-lms' ); ?></button>
		</div>
		<?php
	}

	private static function render_gateways() {
		$paystack = self::gateway_option( 'woocommerce_paystack_settings' );
		$woopay   = self::gateway_option( 'woocommerce_woocommerce_payments_settings' );
		$bacs     = self::gateway_option( 'woocommerce_bacs_settings' );

		$paystack_on = 'yes' === ( $paystack['enabled'] ?? 'no' );
		$woopay_on   = 'yes' === ( $woopay['enabled'] ?? 'no' );
		$bacs_on     = 'yes' === ( $bacs['enabled'] ?? 'no' );

		$webhook_url = ( function_exists( 'WC' ) && WC() ) ? WC()->api_request_url( 'Tbz_WC_Paystack_Webhook' ) : home_url( '/wc-api/Tbz_WC_Paystack_Webhook/' );
		?>
		<div style="width:100%">
			<div class="sv-set__gateway" data-gateway="paystack">
				<?php self::gateway_head( 'Paystack', __( 'Cards, bank transfer and USSD via Paystack.', 'skillzversity-lms' ), $paystack_on ); ?>
				<div class="sv-set__gateway-body" hidden>
					<input type="hidden" name="settings[gw][paystack][_present]" value="1">
					<?php
					self::toggle_row( 'settings[gw][paystack][enabled]', __( 'Enable Paystack', 'skillzversity-lms' ), __( 'Accept payments through Paystack at checkout.', 'skillzversity-lms' ), $paystack_on );
					self::toggle_row( 'settings[gw][paystack][testmode]', __( 'Test Mode', 'skillzversity-lms' ), __( 'Use the test keys below; no real money moves.', 'skillzversity-lms' ), 'yes' === ( $paystack['testmode'] ?? 'no' ) );
					self::text_row( 'settings[gw][paystack][test_public_key]', __( 'Test Public Key', 'skillzversity-lms' ), '', $paystack['test_public_key'] ?? '' );
					self::text_row( 'settings[gw][paystack][test_secret_key]', __( 'Test Secret Key', 'skillzversity-lms' ), '', $paystack['test_secret_key'] ?? '', true );
					self::text_row( 'settings[gw][paystack][live_public_key]', __( 'Live Public Key', 'skillzversity-lms' ), '', $paystack['live_public_key'] ?? '' );
					self::text_row( 'settings[gw][paystack][live_secret_key]', __( 'Live Secret Key', 'skillzversity-lms' ), '', $paystack['live_secret_key'] ?? '', true );
					?>
					<div class="sv-set__row">
						<div class="sv-set__label">
							<span class="sv-set__label-text"><?php esc_html_e( 'Webhook URL', 'skillzversity-lms' ); ?></span>
							<span class="sv-set__desc"><?php esc_html_e( 'Paste this into your Paystack dashboard (Settings → API Keys & Webhooks) so payments still verify if the buyer’s browser drops the return.', 'skillzversity-lms' ); ?></span>
						</div>
						<div class="sv-set__control">
							<span class="sv-set__webhook">
								<code id="sv-paystack-webhook"><?php echo esc_html( $webhook_url ); ?></code>
								<button type="button" class="button" data-copy="#sv-paystack-webhook"><?php esc_html_e( 'Copy', 'skillzversity-lms' ); ?></button>
							</span>
						</div>
					</div>
				</div>
			</div>

			<div class="sv-set__gateway" data-gateway="woocommerce_payments">
				<?php self::gateway_head( 'WooPayments (Stripe)', __( 'Cards and wallets powered by Stripe through WooPayments.', 'skillzversity-lms' ), $woopay_on ); ?>
				<div class="sv-set__gateway-body" hidden>
					<input type="hidden" name="settings[gw][woocommerce_payments][_present]" value="1">
					<?php
					self::toggle_row( 'settings[gw][woocommerce_payments][enabled]', __( 'Enable WooPayments', 'skillzversity-lms' ), __( 'Accept card payments through WooPayments (Stripe).', 'skillzversity-lms' ), $woopay_on );
					self::toggle_row( 'settings[gw][woocommerce_payments][test_mode]', __( 'Test Mode', 'skillzversity-lms' ), __( 'Use Stripe test mode; no real money moves.', 'skillzversity-lms' ), 'yes' === ( $woopay['test_mode'] ?? 'no' ) );
					?>
					<div class="sv-set__row">
						<div class="sv-set__label">
							<span class="sv-set__label-text"><?php esc_html_e( 'Stripe Account', 'skillzversity-lms' ); ?></span>
							<span class="sv-set__desc"><?php echo esc_html( self::woopayments_account_status() ); ?></span>
						</div>
						<div class="sv-set__control">
							<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=wc-settings&tab=checkout&section=woocommerce_payments' ) ); ?>"><?php esc_html_e( 'Manage in WooCommerce → Payments', 'skillzversity-lms' ); ?></a>
						</div>
					</div>
					<div class="sv-set__row">
						<div class="sv-set__label">
							<span class="sv-set__label-text"><?php esc_html_e( 'Webhooks', 'skillzversity-lms' ); ?></span>
							<span class="sv-set__desc"><?php esc_html_e( 'WooPayments registers and manages its Stripe webhooks automatically — there is no webhook URL to copy here.', 'skillzversity-lms' ); ?></span>
						</div>
						<div class="sv-set__control"></div>
					</div>
				</div>
			</div>

			<div class="sv-set__gateway" data-gateway="bacs">
				<?php self::gateway_head( __( 'Offline Payment', 'skillzversity-lms' ), __( 'Direct bank transfer (BACS) — orders are held until payment is confirmed manually.', 'skillzversity-lms' ), $bacs_on ); ?>
				<div class="sv-set__gateway-body" hidden>
					<input type="hidden" name="settings[gw][bacs][_present]" value="1">
					<?php
					self::toggle_row( 'settings[gw][bacs][enabled]', __( 'Enable Offline Payment', 'skillzversity-lms' ), __( 'Let buyers pay by direct bank transfer.', 'skillzversity-lms' ), $bacs_on );
					?>
					<div class="sv-set__row">
						<div class="sv-set__label">
							<span class="sv-set__label-text"><?php esc_html_e( 'Instructions', 'skillzversity-lms' ); ?></span>
							<span class="sv-set__desc"><?php esc_html_e( 'Shown on the thank-you page and in order emails. Bank account details themselves are managed in WooCommerce → Payments → Offline Payment.', 'skillzversity-lms' ); ?></span>
						</div>
						<div class="sv-set__control">
							<textarea name="settings[gw][bacs][instructions]" rows="4"><?php echo esc_textarea( (string) ( $bacs['instructions'] ?? '' ) ); ?></textarea>
						</div>
					</div>
				</div>
			</div>

			<p class="sv-set__desc">
				<?php esc_html_e( 'PayPal, Razorpay and Mollie are not installed on this site. Install a gateway from WooCommerce extensions to add it here.', 'skillzversity-lms' ); ?>
				<a href="<?php echo esc_url( admin_url( 'plugin-install.php' ) ); ?>"><?php esc_html_e( 'Browse extensions', 'skillzversity-lms' ); ?></a>
			</p>
		</div>
		<?php
	}

	private static function woopayments_account_status() {
		if ( class_exists( 'WC_Payments' ) && method_exists( 'WC_Payments', 'get_account_service' ) ) {
			try {
				$service = WC_Payments::get_account_service();
				if ( $service && method_exists( $service, 'get_cached_account_data' ) ) {
					$data = $service->get_cached_account_data();
					if ( is_array( $data ) && ! empty( $data['account_id'] ) ) {
						return __( 'Connected to Stripe.', 'skillzversity-lms' );
					}
					return __( 'Not connected yet — connect your Stripe account to start taking card payments.', 'skillzversity-lms' );
				}
			} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
				// Fall through to the generic line below.
			}
		}
		return __( 'Connection is managed in WooCommerce → Settings → Payments.', 'skillzversity-lms' );
	}

	// ---------------------------------------------------------------------
	// Taxes
	// ---------------------------------------------------------------------

	/** @return array<string,string> slug => label, standard class first. */
	private static function tax_classes() {
		$classes = array( '' => __( 'Standard rate', 'skillzversity-lms' ) );
		if ( class_exists( 'WC_Tax' ) ) {
			foreach ( (array) WC_Tax::get_tax_rate_classes() as $class ) {
				if ( isset( $class->slug, $class->name ) ) {
					$classes[ (string) $class->slug ] = (string) $class->name;
				}
			}
		}
		return $classes;
	}

	/** Tax rates table (or empty state). Returned as HTML for AJAX swaps. */
	public static function tax_list_html() {
		if ( ! class_exists( 'WC_Tax' ) ) {
			return '<p class="sv-set__desc">' . esc_html__( 'WooCommerce is not active, so tax rates cannot be managed.', 'skillzversity-lms' ) . '</p>';
		}
		$classes   = self::tax_classes();
		$countries = ( function_exists( 'WC' ) && WC() && WC()->countries ) ? WC()->countries->get_countries() : array();
		$rows      = array();
		foreach ( array_keys( $classes ) as $slug ) {
			foreach ( (array) WC_Tax::get_rates_for_tax_class( $slug ) as $rate ) {
				$rows[] = array( $slug, $rate );
			}
		}
		if ( empty( $rows ) ) {
			return '<div class="sv-set__empty"><p>' . esc_html__( 'No tax rates found', 'skillzversity-lms' ) . '</p>'
				. '<p class="sv-set__desc">' . esc_html__( 'Add a rate for the countries you sell to and it will be calculated at checkout.', 'skillzversity-lms' ) . '</p>'
				. '<button type="button" class="button button-primary" data-tax-add-toggle>' . esc_html__( 'Add Tax Rate', 'skillzversity-lms' ) . '</button></div>';
		}
		ob_start();
		?>
		<table class="sv-set__matrix">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Name', 'skillzversity-lms' ); ?></th>
					<th><?php esc_html_e( 'Country', 'skillzversity-lms' ); ?></th>
					<th><?php esc_html_e( 'State', 'skillzversity-lms' ); ?></th>
					<th><?php esc_html_e( 'Rate %', 'skillzversity-lms' ); ?></th>
					<th><?php esc_html_e( 'Class', 'skillzversity-lms' ); ?></th>
					<th><?php esc_html_e( 'Priority', 'skillzversity-lms' ); ?></th>
					<th><?php esc_html_e( 'Actions', 'skillzversity-lms' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $rows as list( $slug, $rate ) ) : ?>
					<tr>
						<td><?php echo esc_html( $rate->tax_rate_name ); ?></td>
						<td><?php echo esc_html( '' !== (string) $rate->tax_rate_country ? ( $countries[ $rate->tax_rate_country ] ?? $rate->tax_rate_country ) : __( 'All countries', 'skillzversity-lms' ) ); ?></td>
						<td><?php echo esc_html( '' !== (string) $rate->tax_rate_state ? $rate->tax_rate_state : '—' ); ?></td>
						<td><?php echo esc_html( number_format_i18n( (float) $rate->tax_rate, 2 ) ); ?></td>
						<td><?php echo esc_html( $classes[ $slug ] ?? $slug ); ?></td>
						<td><?php echo esc_html( $rate->tax_rate_priority ); ?></td>
						<td><button type="button" class="button-link sv-set__danger" data-tax-delete="<?php echo esc_attr( $rate->tax_rate_id ); ?>"><?php esc_html_e( 'Delete', 'skillzversity-lms' ); ?></button></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<p><button type="button" class="button" data-tax-add-toggle><?php esc_html_e( 'Add Tax Rate', 'skillzversity-lms' ); ?></button></p>
		<?php
		return ob_get_clean();
	}

	private static function render_taxrates() {
		$classes   = self::tax_classes();
		$countries = ( function_exists( 'WC' ) && WC() && WC()->countries ) ? WC()->countries->get_countries() : array();
		?>
		<div style="width:100%" id="sv-tax-wrap">
			<div id="sv-tax-list"><?php echo self::tax_list_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- renderer escapes internally. ?></div>
			<div id="sv-tax-form" hidden>
				<div class="sv-set__row">
					<div class="sv-set__label"><span class="sv-set__label-text"><?php esc_html_e( 'Rate Name', 'skillzversity-lms' ); ?></span></div>
					<div class="sv-set__control"><input type="text" id="sv-tax-name" placeholder="<?php esc_attr_e( 'e.g. VAT, GST, HST', 'skillzversity-lms' ); ?>"></div>
				</div>
				<div class="sv-set__row">
					<div class="sv-set__label"><span class="sv-set__label-text"><?php esc_html_e( 'Country', 'skillzversity-lms' ); ?></span></div>
					<div class="sv-set__control">
						<select id="sv-tax-country">
							<option value=""><?php esc_html_e( 'All countries', 'skillzversity-lms' ); ?></option>
							<?php foreach ( $countries as $code => $name ) : ?>
								<option value="<?php echo esc_attr( $code ); ?>"><?php echo esc_html( $name ); ?></option>
							<?php endforeach; ?>
						</select>
					</div>
				</div>
				<div class="sv-set__row">
					<div class="sv-set__label">
						<span class="sv-set__label-text"><?php esc_html_e( 'State / Province', 'skillzversity-lms' ); ?></span>
						<span class="sv-set__desc"><?php esc_html_e( 'Two-letter code (e.g. ON). Leave blank for the whole country.', 'skillzversity-lms' ); ?></span>
					</div>
					<div class="sv-set__control"><input type="text" id="sv-tax-state" maxlength="10"></div>
				</div>
				<div class="sv-set__row">
					<div class="sv-set__label"><span class="sv-set__label-text"><?php esc_html_e( 'Rate %', 'skillzversity-lms' ); ?></span></div>
					<div class="sv-set__control"><span class="sv-set__number"><input type="number" id="sv-tax-rate" min="0" max="999" step="0.01" value="0"><span class="sv-set__suffix">%</span></span></div>
				</div>
				<div class="sv-set__row">
					<div class="sv-set__label"><span class="sv-set__label-text"><?php esc_html_e( 'Tax Class', 'skillzversity-lms' ); ?></span></div>
					<div class="sv-set__control">
						<select id="sv-tax-class">
							<?php foreach ( $classes as $slug => $label ) : ?>
								<option value="<?php echo esc_attr( $slug ); ?>"><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
					</div>
				</div>
				<div class="sv-set__row">
					<div class="sv-set__label">
						<span class="sv-set__label-text"><?php esc_html_e( 'Apply to Shipping', 'skillzversity-lms' ); ?></span>
						<span class="sv-set__desc"><?php esc_html_e( 'Also tax shipping charges at this rate.', 'skillzversity-lms' ); ?></span>
					</div>
					<div class="sv-set__control">
						<label class="sv-set__toggle">
							<input type="checkbox" id="sv-tax-shipping" value="1">
							<span class="sv-set__toggle-ui" aria-hidden="true"></span>
							<span class="screen-reader-text"><?php esc_html_e( 'Apply to Shipping', 'skillzversity-lms' ); ?></span>
						</label>
					</div>
				</div>
				<p>
					<button type="button" class="button button-primary" id="sv-tax-save"><?php esc_html_e( 'Add Tax Rate', 'skillzversity-lms' ); ?></button>
					<button type="button" class="button" id="sv-tax-cancel"><?php esc_html_e( 'Cancel', 'skillzversity-lms' ); ?></button>
				</p>
			</div>
		</div>
		<script>
		(function () {
			var wrap = document.getElementById('sv-tax-wrap');
			if (!wrap) return;
			var list = document.getElementById('sv-tax-list');
			var form = document.getElementById('sv-tax-form');
			var cfg = window.SVSettings || {};
			function toast(msg, err) { if (window.SVSet) window.SVSet.toast(msg, err); }
			function post(data) {
				var fd = new FormData();
				fd.append('nonce', cfg.nonce || '');
				Object.keys(data).forEach(function (k) { fd.append(k, data[k]); });
				return fetch(cfg.ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); });
			}
			wrap.addEventListener('click', function (e) {
				if (e.target.closest('[data-tax-add-toggle]')) { form.hidden = false; document.getElementById('sv-tax-name').focus(); return; }
				var del = e.target.closest('[data-tax-delete]');
				if (del) {
					if (!window.confirm('Delete this tax rate?')) return;
					post({ action: 'sv_tax_delete', rate_id: del.getAttribute('data-tax-delete') }).then(function (res) {
						if (res && res.success) { list.innerHTML = res.data.html; toast(res.data.message); }
						else { toast((res && res.data && res.data.message) || 'Delete failed.', true); }
					}).catch(function () { toast('Delete failed.', true); });
				}
			});
			document.getElementById('sv-tax-cancel').addEventListener('click', function () { form.hidden = true; });
			function save() {
				post({
					action: 'sv_tax_add',
					tax_name: document.getElementById('sv-tax-name').value,
					tax_country: document.getElementById('sv-tax-country').value,
					tax_state: document.getElementById('sv-tax-state').value,
					tax_rate: document.getElementById('sv-tax-rate').value,
					tax_class: document.getElementById('sv-tax-class').value,
					tax_shipping: document.getElementById('sv-tax-shipping').checked ? '1' : '0'
				}).then(function (res) {
					if (res && res.success) {
						list.innerHTML = res.data.html;
						form.hidden = true;
						document.getElementById('sv-tax-name').value = '';
						document.getElementById('sv-tax-state').value = '';
						document.getElementById('sv-tax-rate').value = '0';
						toast(res.data.message);
					} else { toast((res && res.data && res.data.message) || 'Could not add the tax rate.', true); }
				}).catch(function () { toast('Could not add the tax rate.', true); });
			}
			document.getElementById('sv-tax-save').addEventListener('click', save);
			form.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); save(); } });
		})();
		</script>
		<?php
	}

	public static function ajax_tax_add() {
		check_ajax_referer( SV_Settings::NONCE, 'nonce' );
		if ( ! current_user_can( SV_Settings::CAP ) ) {
			wp_send_json_error( array( 'message' => __( 'Access denied.', 'skillzversity-lms' ) ), 403 );
		}
		if ( ! class_exists( 'WC_Tax' ) ) {
			wp_send_json_error( array( 'message' => __( 'WooCommerce is not active.', 'skillzversity-lms' ) ), 400 );
		}
		$name = isset( $_POST['tax_name'] ) ? sanitize_text_field( wp_unslash( $_POST['tax_name'] ) ) : '';
		if ( '' === $name ) {
			wp_send_json_error( array( 'message' => __( 'Give the tax rate a name.', 'skillzversity-lms' ) ), 400 );
		}
		$country = isset( $_POST['tax_country'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_POST['tax_country'] ) ) ) : '';
		$countries = ( function_exists( 'WC' ) && WC() && WC()->countries ) ? WC()->countries->get_countries() : array();
		if ( '' !== $country && ! isset( $countries[ $country ] ) ) {
			$country = '';
		}
		$state = isset( $_POST['tax_state'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_POST['tax_state'] ) ) ) : '';
		$rate  = isset( $_POST['tax_rate'] ) ? max( 0, min( 999, (float) $_POST['tax_rate'] ) ) : 0;
		$class = isset( $_POST['tax_class'] ) ? sanitize_title( wp_unslash( $_POST['tax_class'] ) ) : '';
		if ( ! array_key_exists( $class, self::tax_classes() ) ) {
			$class = '';
		}
		$shipping = isset( $_POST['tax_shipping'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['tax_shipping'] ) ) ? 1 : 0;

		$id = WC_Tax::_insert_tax_rate( array(
			'tax_rate_country'  => $country,
			'tax_rate_state'    => $state,
			'tax_rate'          => $rate,
			'tax_rate_name'     => $name,
			'tax_rate_priority' => 1,
			'tax_rate_compound' => 0,
			'tax_rate_shipping' => $shipping,
			'tax_rate_class'    => $class,
			'tax_rate_order'    => 0,
		) );
		if ( ! $id ) {
			wp_send_json_error( array( 'message' => __( 'Could not add the tax rate.', 'skillzversity-lms' ) ), 500 );
		}
		wp_send_json_success( array(
			'message' => __( 'Tax rate added.', 'skillzversity-lms' ),
			'html'    => self::tax_list_html(),
			'rate_id' => (int) $id,
		) );
	}

	public static function ajax_tax_delete() {
		check_ajax_referer( SV_Settings::NONCE, 'nonce' );
		if ( ! current_user_can( SV_Settings::CAP ) ) {
			wp_send_json_error( array( 'message' => __( 'Access denied.', 'skillzversity-lms' ) ), 403 );
		}
		if ( ! class_exists( 'WC_Tax' ) ) {
			wp_send_json_error( array( 'message' => __( 'WooCommerce is not active.', 'skillzversity-lms' ) ), 400 );
		}
		$rate_id = isset( $_POST['rate_id'] ) ? absint( $_POST['rate_id'] ) : 0;
		if ( ! $rate_id || ! WC_Tax::_get_tax_rate( $rate_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Tax rate not found.', 'skillzversity-lms' ) ), 404 );
		}
		WC_Tax::_delete_tax_rate( $rate_id );
		wp_send_json_success( array(
			'message' => __( 'Tax rate deleted.', 'skillzversity-lms' ),
			'html'    => self::tax_list_html(),
		) );
	}

	// ---------------------------------------------------------------------
	// Subscriptions: membership plans list
	// ---------------------------------------------------------------------

	private static function render_plans() {
		$plans    = get_posts( array(
			'post_type'      => 'sv_plan',
			'post_status'    => array( 'publish', 'draft' ),
			'posts_per_page' => -1,
			'orderby'        => 'title',
			'order'          => 'ASC',
		) );
		$new_url  = admin_url( 'admin.php?page=sv-p2-plans' );
		?>
		<div style="width:100%">
			<p style="display:flex;justify-content:space-between;align-items:center;gap:12px">
				<span class="sv-set__desc"><?php esc_html_e( 'Fixed-duration membership passes. Buying a plan enrolls the student in the covered courses until the pass expires.', 'skillzversity-lms' ); ?></span>
				<a class="button button-primary" href="<?php echo esc_url( $new_url ); ?>"><?php esc_html_e( 'New Membership Plan', 'skillzversity-lms' ); ?></a>
			</p>
			<?php if ( empty( $plans ) ) : ?>
				<div class="sv-set__empty">
					<p><?php esc_html_e( 'No membership plans yet', 'skillzversity-lms' ); ?></p>
					<p class="sv-set__desc"><?php esc_html_e( 'Create your first plan to sell time-boxed access to your courses.', 'skillzversity-lms' ); ?></p>
					<a class="button button-primary" href="<?php echo esc_url( $new_url ); ?>"><?php esc_html_e( 'New Membership Plan', 'skillzversity-lms' ); ?></a>
				</div>
			<?php else : ?>
				<div class="sv-set__plans">
					<?php foreach ( $plans as $plan ) :
						$price   = class_exists( 'SV_P2_Subscriptions' ) ? SV_P2_Subscriptions::plan_price( $plan->ID ) : (float) get_post_meta( $plan->ID, '_sv_plan_price', true );
						$days    = class_exists( 'SV_P2_Subscriptions' ) ? SV_P2_Subscriptions::plan_duration( $plan->ID ) : max( 1, (int) get_post_meta( $plan->ID, '_sv_plan_duration_days', true ) );
						$all     = class_exists( 'SV_P2_Subscriptions' ) ? SV_P2_Subscriptions::plan_all_access( $plan->ID ) : (bool) get_post_meta( $plan->ID, '_sv_plan_all_access', true );
						$courses = class_exists( 'SV_P2_Subscriptions' ) ? count( SV_P2_Subscriptions::plan_courses( $plan->ID ) ) : count( (array) get_post_meta( $plan->ID, '_sv_plan_course_ids', true ) );
						$edit    = add_query_arg( array( 'page' => 'sv-p2-plans', 'plan_id' => $plan->ID ), admin_url( 'admin.php' ) );
						?>
						<div class="sv-set__plan">
							<strong><?php echo esc_html( $plan->post_title ); ?></strong>
							<span><?php echo wp_kses_post( function_exists( 'wc_price' ) ? wc_price( $price ) : esc_html( number_format_i18n( $price, 2 ) ) ); ?></span>
							<span class="sv-set__desc"><?php echo esc_html( sprintf( __( '%d days', 'skillzversity-lms' ), $days ) ); ?></span>
							<span class="sv-set__desc"><?php echo esc_html( $all ? __( 'All-access', 'skillzversity-lms' ) : sprintf( __( '%d courses', 'skillzversity-lms' ), $courses ) ); ?></span>
							<span class="sv-set__desc"><?php echo esc_html( 'publish' === $plan->post_status ? __( 'Active', 'skillzversity-lms' ) : __( 'Draft', 'skillzversity-lms' ) ); ?></span>
							<a class="button" href="<?php echo esc_url( $edit ); ?>"><?php esc_html_e( 'Edit', 'skillzversity-lms' ); ?></a>
						</div>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	// =====================================================================
	// Save flow
	// =====================================================================

	public static function sanitize_custom( $out, $raw, $old ) {
		// The core select sanitizer lowercases values with sanitize_key(),
		// which would reject uppercase currency codes (USD, CAD …) and
		// silently fall back to the default. Re-validate currency here.
		if ( isset( $raw['currency'] ) && is_string( $raw['currency'] ) ) {
			$code = strtoupper( sanitize_text_field( $raw['currency'] ) );
			if ( array_key_exists( $code, SV_Settings::currency_choices() ) ) {
				$out['currency'] = $code;
			}
		}

		// Gateway submissions arrive as settings[gw][...]. Capture them for
		// after_save; never persist them (or their secrets) in sv_lms_settings.
		unset( $out['gw'], $out['_gateways'] );
		self::$pending_gateways = null;
		if ( isset( $raw['gw'] ) && is_array( $raw['gw'] ) ) {
			$gw = $raw['gw'];
			$pending = array();
			if ( isset( $gw['paystack'] ) && is_array( $gw['paystack'] ) ) {
				$p = $gw['paystack'];
				$pending['paystack'] = array(
					'enabled'          => ! empty( $p['enabled'] ),
					'testmode'         => ! empty( $p['testmode'] ),
					'test_public_key'  => isset( $p['test_public_key'] ) ? sanitize_text_field( $p['test_public_key'] ) : '',
					'test_secret_key'  => isset( $p['test_secret_key'] ) ? trim( sanitize_text_field( $p['test_secret_key'] ) ) : '',
					'live_public_key'  => isset( $p['live_public_key'] ) ? sanitize_text_field( $p['live_public_key'] ) : '',
					'live_secret_key'  => isset( $p['live_secret_key'] ) ? trim( sanitize_text_field( $p['live_secret_key'] ) ) : '',
				);
			}
			if ( isset( $gw['woocommerce_payments'] ) && is_array( $gw['woocommerce_payments'] ) ) {
				$w = $gw['woocommerce_payments'];
				$pending['woocommerce_payments'] = array(
					'enabled'   => ! empty( $w['enabled'] ),
					'test_mode' => ! empty( $w['test_mode'] ),
				);
			}
			if ( isset( $gw['bacs'] ) && is_array( $gw['bacs'] ) ) {
				$b = $gw['bacs'];
				$pending['bacs'] = array(
					'enabled'      => ! empty( $b['enabled'] ),
					'instructions' => isset( $b['instructions'] ) ? sanitize_textarea_field( $b['instructions'] ) : '',
				);
			}
			self::$pending_gateways = $pending;
		}
		return $out;
	}

	public static function after_save( $settings, $old ) {
		self::apply_gateways();
		self::sync_woocommerce_options( is_array( $settings ) ? $settings : array(), is_array( $old ) ? $old : array() );
	}

	private static function apply_gateways() {
		if ( null === self::$pending_gateways ) {
			return;
		}
		$pending = self::$pending_gateways;
		self::$pending_gateways = null;

		if ( isset( $pending['paystack'] ) ) {
			$opt = self::gateway_option( 'woocommerce_paystack_settings' );
			$p   = $pending['paystack'];
			$opt['enabled']         = $p['enabled'] ? 'yes' : 'no';
			$opt['testmode']        = $p['testmode'] ? 'yes' : 'no';
			$opt['test_public_key'] = $p['test_public_key'];
			$opt['live_public_key'] = $p['live_public_key'];
			// Blank secret = keep the saved secret.
			if ( '' !== $p['test_secret_key'] ) {
				$opt['test_secret_key'] = $p['test_secret_key'];
			}
			if ( '' !== $p['live_secret_key'] ) {
				$opt['live_secret_key'] = $p['live_secret_key'];
			}
			update_option( 'woocommerce_paystack_settings', $opt );
		}

		if ( isset( $pending['woocommerce_payments'] ) ) {
			$opt = self::gateway_option( 'woocommerce_woocommerce_payments_settings' );
			$opt['enabled']   = $pending['woocommerce_payments']['enabled'] ? 'yes' : 'no';
			$opt['test_mode'] = $pending['woocommerce_payments']['test_mode'] ? 'yes' : 'no';
			update_option( 'woocommerce_woocommerce_payments_settings', $opt );
		}

		if ( isset( $pending['bacs'] ) ) {
			$opt = self::gateway_option( 'woocommerce_bacs_settings' );
			$opt['enabled']      = $pending['bacs']['enabled'] ? 'yes' : 'no';
			$opt['instructions'] = $pending['bacs']['instructions'];
			$opt['title']        = __( 'Offline Payment', 'skillzversity-lms' );
			update_option( 'woocommerce_bacs_settings', $opt );
		}
	}

	/**
	 * Push changed monetization/checkout/tax settings into WooCommerce
	 * options. Only keys that differ from the previous settings are
	 * written, so saving an unrelated tab cannot flip store behaviour.
	 */
	private static function sync_woocommerce_options( $s, $old ) {
		$changed = static function ( $key ) use ( $s, $old ) {
			return array_key_exists( $key, $s ) && ( $s[ $key ] ?? null ) !== ( $old[ $key ] ?? null );
		};
		$yesno = static function ( $v ) {
			return ! empty( $v ) ? 'yes' : 'no';
		};

		if ( $changed( 'currency' ) ) {
			$code = strtoupper( (string) $s['currency'] );
			if ( array_key_exists( $code, SV_Settings::currency_choices() ) ) {
				update_option( 'woocommerce_currency', $code );
			}
		}
		if ( $changed( 'currency_position' ) && in_array( $s['currency_position'], array( 'left', 'right', 'left_space', 'right_space' ), true ) ) {
			update_option( 'woocommerce_currency_pos', $s['currency_position'] );
		}
		if ( $changed( 'thousand_separator' ) ) {
			update_option( 'woocommerce_price_thousand_sep', (string) $s['thousand_separator'] );
		}
		if ( $changed( 'decimal_separator' ) ) {
			update_option( 'woocommerce_price_decimal_sep', (string) $s['decimal_separator'] );
		}
		if ( $changed( 'num_decimals' ) ) {
			update_option( 'woocommerce_price_num_decimals', max( 0, min( 6, (int) $s['num_decimals'] ) ) );
		}
		if ( $changed( 'checkout_page' ) && (int) $s['checkout_page'] > 0 ) {
			update_option( 'woocommerce_checkout_page_id', (int) $s['checkout_page'] );
		}
		if ( $changed( 'guest_checkout' ) ) {
			update_option( 'woocommerce_enable_guest_checkout', $yesno( $s['guest_checkout'] ) );
		}
		if ( $changed( 'order_notes' ) ) {
			update_option( 'woocommerce_enable_order_comments', $yesno( $s['order_notes'] ) );
		}
		if ( $changed( 'coupon_enable' ) ) {
			update_option( 'woocommerce_enable_coupons', $yesno( $s['coupon_enable'] ) );
		}
		if ( $changed( 'tax_enabled' ) ) {
			update_option( 'woocommerce_calc_taxes', $yesno( $s['tax_enabled'] ) );
		}
		if ( $changed( 'tax_inclusive' ) ) {
			update_option( 'woocommerce_prices_include_tax', $yesno( $s['tax_inclusive'] ) );
		}
	}

	// =====================================================================
	// Checkout enforcement
	// =====================================================================

	public static function checkout_fields( $fields ) {
		if ( isset( $fields['billing']['billing_phone'] ) ) {
			$require = SV_Settings::bool( 'require_phone' );
			$fields['billing']['billing_phone']['required'] = $require;
			if ( $require ) {
				$validate = isset( $fields['billing']['billing_phone']['validate'] ) ? (array) $fields['billing']['billing_phone']['validate'] : array();
				if ( ! in_array( 'phone', $validate, true ) ) {
					$validate[] = 'phone';
				}
				$fields['billing']['billing_phone']['validate'] = $validate;
			}
		}
		return $fields;
	}

	private static function success_page_url( $order ) {
		$page_id = (int) SV_Settings::get( 'success_page', 0 );
		if ( ! $page_id ) {
			return '';
		}
		$url = get_permalink( $page_id );
		if ( ! $url ) {
			return '';
		}
		if ( $order ) {
			$url = add_query_arg( array(
				'order_id' => $order->get_id(),
				'key'      => $order->get_order_key(),
			), $url );
		}
		return $url;
	}

	public static function order_received_url( $url, $order ) {
		$success = self::success_page_url( $order );
		return '' !== $success ? $success : $url;
	}

	/** Send buyers who land on the Woo order-received endpoint to the success page. */
	public static function maybe_redirect_success() {
		if ( is_admin() ) {
			return;
		}
		$page_id = (int) SV_Settings::get( 'success_page', 0 );
		if ( ! $page_id || is_page( $page_id ) ) {
			return;
		}
		global $wp;
		if ( empty( $wp->query_vars['order-received'] ) ) {
			return;
		}
		$order_id = absint( $wp->query_vars['order-received'] );
		$order    = $order_id && function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
		if ( ! $order ) {
			return;
		}
		$key   = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- order key is the credential, as on the Woo endpoint itself.
		$valid = ( '' !== $key && hash_equals( (string) $order->get_order_key(), $key ) )
			|| ( get_current_user_id() && (int) $order->get_user_id() === get_current_user_id() );
		if ( ! $valid ) {
			return;
		}
		$target = self::success_page_url( $order );
		if ( '' !== $target ) {
			wp_safe_redirect( $target );
			exit;
		}
	}

	/** After a cancelled/failed payment, land on the failure page when one is set. */
	public static function cancel_order_url( $url, $order, $redirect = '' ) {
		$page_id = (int) SV_Settings::get( 'failure_page', 0 );
		if ( $page_id && '' === (string) $redirect ) {
			$failure = get_permalink( $page_id );
			if ( $failure ) {
				$url = add_query_arg( 'redirect', $failure, $url );
			}
		}
		return $url;
	}

	// =====================================================================
	// Invoices
	// =====================================================================

	public static function invoice_number( $order ) {
		$saved = $order ? (string) $order->get_meta( '_sv_invoice_number' ) : '';
		if ( '' !== $saved ) {
			return $saved;
		}
		$prefix = (string) SV_Settings::get( 'invoice_prefix', 'SV-INV-' );
		return $prefix . str_pad( (string) ( $order ? $order->get_id() : 0 ), 6, '0', STR_PAD_LEFT );
	}

	public static function maybe_set_invoice_number( $order_id ) {
		if ( ! SV_Settings::bool( 'invoice_enable' ) || ! function_exists( 'wc_get_order' ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( $order && '' === (string) $order->get_meta( '_sv_invoice_number' ) ) {
			$order->update_meta_data( '_sv_invoice_number', self::invoice_number( $order ) );
			$order->save();
		}
	}

	public static function invoice_email_block( $order, $sent_to_admin, $plain_text = false, $email = null ) {
		if ( $sent_to_admin || ! $order || ! SV_Settings::bool( 'invoice_enable' ) ) {
			return;
		}
		$number  = self::invoice_number( $order );
		$company = (string) SV_Settings::get( 'invoice_company', 'Skillzversity' );
		$address = (string) SV_Settings::get( 'invoice_address', '' );
		$date    = $order->get_date_created() ? $order->get_date_created()->date_i18n( get_option( 'date_format' ) ) : '';
		$total   = $order->get_formatted_order_total();
		if ( $plain_text ) {
			echo "\n" . esc_html__( 'Invoice', 'skillzversity-lms' ) . "\n";
			echo esc_html__( 'Invoice #:', 'skillzversity-lms' ) . ' ' . esc_html( $number ) . "\n";
			if ( '' !== $company ) {
				echo esc_html( $company ) . "\n";
			}
			if ( '' !== $address ) {
				echo esc_html( $address ) . "\n";
			}
			echo esc_html__( 'Date:', 'skillzversity-lms' ) . ' ' . esc_html( $date ) . "\n";
			echo esc_html__( 'Total:', 'skillzversity-lms' ) . ' ' . esc_html( wp_strip_all_tags( $total ) ) . "\n";
			return;
		}
		?>
		<h2><?php esc_html_e( 'Invoice', 'skillzversity-lms' ); ?></h2>
		<table cellspacing="0" cellpadding="6" style="width:100%;border:1px solid #e5e5e5" border="1">
			<tr>
				<th align="left"><?php esc_html_e( 'Invoice #', 'skillzversity-lms' ); ?></th>
				<td><?php echo esc_html( $number ); ?></td>
			</tr>
			<?php if ( '' !== $company ) : ?>
			<tr>
				<th align="left"><?php esc_html_e( 'Company', 'skillzversity-lms' ); ?></th>
				<td><?php echo esc_html( $company ); ?><?php if ( '' !== $address ) : ?><br><?php echo nl2br( esc_html( $address ) ); ?><?php endif; ?></td>
			</tr>
			<?php endif; ?>
			<tr>
				<th align="left"><?php esc_html_e( 'Date', 'skillzversity-lms' ); ?></th>
				<td><?php echo esc_html( $date ); ?></td>
			</tr>
			<tr>
				<th align="left"><?php esc_html_e( 'Total', 'skillzversity-lms' ); ?></th>
				<td><?php echo wp_kses_post( $total ); ?></td>
			</tr>
		</table>
		<?php
	}

	public static function invoice_order_details( $order ) {
		if ( ! $order ) {
			return;
		}
		$number = (string) $order->get_meta( '_sv_invoice_number' );
		if ( '' === $number && ! SV_Settings::bool( 'invoice_enable' ) ) {
			return;
		}
		if ( '' === $number ) {
			$number = self::invoice_number( $order );
		}
		echo '<p><strong>' . esc_html__( 'Invoice #:', 'skillzversity-lms' ) . '</strong> ' . esc_html( $number ) . '</p>';
	}
}
