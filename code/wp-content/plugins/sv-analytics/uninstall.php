<?php
/**
 * Uninstall: remove plugin settings. No custom tables are used.
 * (The _sv_analytics_purchase_tracked order meta is left on orders as a
 * historical record that the purchase event already fired.)
 *
 * @package Skillzversity\Analytics
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'sv_analytics_settings' );
