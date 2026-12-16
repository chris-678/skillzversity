<?php
/**
 * Course marketplace archive.
 *
 * @package Skillzversity_Theme
 */

get_header();
?>

<section class="page-hero">
	<div class="wrap">
		<?php svtheme_breadcrumb(); ?>
		<span class="eyebrow"><?php esc_html_e( 'Course catalogue', 'skillzversity-theme' ); ?></span>
		<h1><?php esc_html_e( 'Explore', 'skillzversity-theme' ); ?> <span class="grad-text"><?php esc_html_e( 'courses', 'skillzversity-theme' ); ?></span></h1>
		<p class="lead"><?php esc_html_e( 'AI, Data Analytics and digital-skills courses built around projects — taught by real instructors who show you how to put AI to work.', 'skillzversity-theme' ); ?></p>
	</div>
</section>

<section class="section" style="padding-top:var(--s-4)">
	<div class="wrap">
		<?php get_template_part( 'template-parts/archive-courses', null, array( 'active_term' => '' ) ); ?>
	</div>
</section>

<?php
get_footer();
