<?php
/**
 * Customer refunded order email
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/emails/customer-refunded-order.php.
 *
 * HOWEVER, on occasion WooCommerce will need to update template files and you
 * (the theme developer) will need to copy the new files to your theme to
 * maintain compatibility. We try to do this as little as possible, but it does
 * happen. When this occurs the version of the template file will be bumped and
 * the readme will list any important changes.
 *
 * @see https://woocommerce.com/document/template-structure/
 * @package WooCommerce\Templates\Emails
 * @version 10.4.0
 */

use Automattic\WooCommerce\Utilities\FeaturesUtil;

defined( 'ABSPATH' ) || exit;

$email_improvements_enabled = FeaturesUtil::feature_is_enabled( 'email_improvements' );

/*
 * @hooked WC_Emails::email_header() Output the email header
 */
do_action( 'woocommerce_email_header', $email_heading, $email ); ?>

<p>
<?php
if ( ! empty( $order->get_billing_first_name() ) ) {
	/* translators: %s: Customer first name */
	printf( esc_html__( 'Hi %s,', 'woocommerce' ), esc_html( $order->get_billing_first_name() ) );
} else {
	printf( esc_html__( 'Hello,', 'woocommerce' ) );
}
?>
</p>
<p>
<?php
if ( $partial_refund ) {
	printf( esc_html__( 'A partial refund has been issued for your order #%s.', 'woocommerce' ), esc_html( $order->get_order_number() ) );
} else {
	printf( esc_html__( 'A refund has been issued for your order #%s.', 'woocommerce' ), esc_html( $order->get_order_number() ) );
}
?>
</p>
<p><?php printf( esc_html__( 'Refund amount: %s. Refunds are returned to your original payment method and in the original payment currency. The time it takes to appear depends on your bank or payment provider.', 'woocommerce' ), wp_kses_post( wc_price( $order->get_total_refunded(), array( 'currency' => $order->get_currency() ) ) ) ); ?></p>
<p class="sv-cta"><a href="<?php echo esc_url( $order->get_view_order_url() ); ?>"><?php esc_html_e( 'View order', 'woocommerce' ); ?></a></p>
<p><?php esc_html_e( 'The refund details are summarised below for your records.', 'woocommerce' ); ?></p>

<?php

/*
 * @hooked WC_Emails::order_details() Shows the order details table.
 * @hooked WC_Structured_Data::generate_order_data() Generates structured data.
 * @hooked WC_Structured_Data::output_structured_data() Outputs structured data.
 * @since 2.5.0
 */
do_action( 'woocommerce_email_order_details', $order, $sent_to_admin, $plain_text, $email );

/*
 * @hooked WC_Emails::order_meta() Shows order meta data.
 */
do_action( 'woocommerce_email_order_meta', $order, $sent_to_admin, $plain_text, $email );

/*
 * @hooked WC_Emails::customer_details() Shows customer details
 * @hooked WC_Emails::email_address() Shows email address
 */
do_action( 'woocommerce_email_customer_details', $order, $sent_to_admin, $plain_text, $email );

/**
 * Show user-defined additional content - this is set in each email's settings.
 */
if ( $additional_content ) {
	echo $email_improvements_enabled ? '<table border="0" cellpadding="0" cellspacing="0" width="100%" role="presentation"><tr><td class="email-additional-content">' : '';
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
	echo $email_improvements_enabled ? '</td></tr></table>' : '';
}

/*
 * @hooked WC_Emails::email_footer() Output the email footer
 */

?>
<p class="sv-support"><?php printf( esc_html__( 'Questions about your order? Reply to this email or write to %s — we are happy to help.', 'woocommerce' ), '<a href="mailto:support@skillzversity.com">support@skillzversity.com</a>' ); ?></p>
<p class="sv-signoff"><?php esc_html_e( 'Warm regards,', 'woocommerce' ); ?><br><strong><?php esc_html_e( 'Team Skillzversity', 'woocommerce' ); ?></strong></p>
<?php
do_action( 'woocommerce_email_footer', $email );
