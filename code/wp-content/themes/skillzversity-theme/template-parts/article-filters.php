<?php
/**
 * Article category filter chips (Articles hub + category archives).
 *
 * @package Skillzversity_Theme
 */

$sv_current_slug = '';
if ( is_category() ) {
	$sv_term = get_queried_object();
	if ( $sv_term instanceof WP_Term ) {
		$sv_current_slug = $sv_term->slug;
	}
}
$sv_is_hub = is_home() && ! is_front_page();
?>
<nav class="article-filters" aria-label="<?php esc_attr_e( 'Filter articles by category', 'skillzversity-theme' ); ?>">
	<a class="article-filter<?php echo $sv_is_hub ? ' active' : ''; ?>" href="<?php echo esc_url( home_url( '/articles/' ) ); ?>"<?php echo $sv_is_hub ? ' aria-current="page"' : ''; ?>>
		<?php esc_html_e( 'All Articles', 'skillzversity-theme' ); ?>
	</a>
	<?php foreach ( svtheme_article_categories() as $sv_cat ) : ?>
		<?php $sv_count = svtheme_article_category_count( $sv_cat->term_id ); ?>
		<a class="article-filter<?php echo $sv_current_slug === $sv_cat->slug ? ' active' : ''; ?>" href="<?php echo esc_url( get_category_link( $sv_cat ) ); ?>"<?php echo $sv_current_slug === $sv_cat->slug ? ' aria-current="page"' : ''; ?>>
			<?php echo esc_html( $sv_cat->name ); ?>
			<?php if ( $sv_count > 0 ) : ?><span class="article-filter-count"><?php echo esc_html( number_format_i18n( $sv_count ) ); ?></span><?php endif; ?>
		</a>
	<?php endforeach; ?>
</nav>
