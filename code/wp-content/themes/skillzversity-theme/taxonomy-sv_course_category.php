<?php
/**
 * Course category archive.
 *
 * @package Skillzversity_Theme
 */

get_header();

$term = get_queried_object();
?>

<section class="page-hero">
	<div class="wrap">
		<?php svtheme_breadcrumb(); ?>
		<span class="eyebrow"><?php esc_html_e( 'Category', 'skillzversity-theme' ); ?></span>
		<h1><?php echo esc_html( single_term_title( '', false ) ); ?></h1>
		<?php if ( $term && ! empty( $term->description ) ) : ?>
			<p class="lead"><?php echo esc_html( $term->description ); ?></p>
		<?php else : ?>
			<p class="lead"><?php esc_html_e( 'A complete learning path — start at the foundations and build to job-ready projects.', 'skillzversity-theme' ); ?></p>
		<?php endif; ?>
	</div>
</section>

<section class="section" style="padding-top:var(--s-4)">
	<div class="wrap">
		<?php get_template_part( 'template-parts/archive-courses', null, array( 'active_term' => $term ? $term->slug : '' ) ); ?>
	</div>
</section>

<?php
get_footer();
