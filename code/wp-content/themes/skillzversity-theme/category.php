<?php
/**
 * Article category archive (/articles/category/<slug>/).
 *
 * @package Skillzversity_Theme
 */

get_header();

$sv_term = get_queried_object();
$sv_name = $sv_term instanceof WP_Term ? $sv_term->name : single_cat_title( '', false );
$sv_desc = $sv_term instanceof WP_Term ? trim( (string) $sv_term->description ) : '';
if ( '' === $sv_desc ) {
	$sv_desc = sprintf(
		/* translators: %s: category name. */
		__( 'Practical %s articles from Skillzversity — guides, workflows and career advice to help you build job-ready skills.', 'skillzversity-theme' ),
		strtolower( $sv_name )
	);
}
$sv_courses_url = get_post_type_archive_link( 'sv_course' ) ? get_post_type_archive_link( 'sv_course' ) : home_url( '/courses/' );
?>

<section class="page-hero articles-hero">
	<div class="wrap">
		<?php svtheme_breadcrumb(); ?>
		<span class="eyebrow"><?php esc_html_e( 'Articles', 'skillzversity-theme' ); ?></span>
		<h1><?php echo esc_html( $sv_name ); ?></h1>
		<p class="lead"><?php echo esc_html( wp_strip_all_tags( $sv_desc ) ); ?></p>
	</div>
</section>

<section class="section" style="padding-top:var(--s-4)">
	<div class="wrap">
		<?php get_template_part( 'template-parts/article-filters' ); ?>

		<?php if ( have_posts() ) : ?>
			<div class="grid grid-3">
				<?php
				while ( have_posts() ) :
					the_post();
					get_template_part( 'template-parts/post-card' );
				endwhile;
				?>
			</div>
			<nav class="pagination" aria-label="<?php esc_attr_e( 'Article pages', 'skillzversity-theme' ); ?>">
				<?php
				echo wp_kses_post(
					paginate_links(
						array(
							'prev_text' => __( '← Prev', 'skillzversity-theme' ),
							'next_text' => __( 'Next →', 'skillzversity-theme' ),
						)
					)
				);
				?>
			</nav>
		<?php else : ?>
			<div class="empty-state">
				<div class="empty-ic"><?php svtheme_icon( 'book' ); ?></div>
				<h3><?php esc_html_e( 'No articles here yet', 'skillzversity-theme' ); ?></h3>
				<p><?php esc_html_e( 'New guides are on the way. Browse all articles or explore our courses meanwhile.', 'skillzversity-theme' ); ?></p>
				<p style="display:flex;gap:.6rem;flex-wrap:wrap;justify-content:center">
					<a class="btn btn-primary" href="<?php echo esc_url( home_url( '/articles/' ) ); ?>"><?php esc_html_e( 'All articles', 'skillzversity-theme' ); ?></a>
					<a class="btn btn-ghost" href="<?php echo esc_url( $sv_courses_url ); ?>"><?php esc_html_e( 'Explore courses', 'skillzversity-theme' ); ?></a>
				</p>
			</div>
		<?php endif; ?>
	</div>
</section>

<?php
get_footer();
