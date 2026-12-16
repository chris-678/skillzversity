<?php
/**
 * Uninstall: remove settings, sitemap cache and per-post SEO meta.
 * No custom tables are used by this plugin.
 *
 * @package Skillzversity\Seo
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'sv_seo_settings' );
delete_transient( 'sv_seo_sitemap_xml' );

foreach ( array( '_sv_seo_title', '_sv_seo_description', '_sv_seo_keyphrase', '_sv_seo_noindex', '_sv_seo_og_image' ) as $meta_key ) {
	delete_post_meta_by_key( $meta_key );
}

flush_rewrite_rules();
