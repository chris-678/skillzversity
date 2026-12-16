<?php
/**
 * Template Name: Instructor Studio
 * Description: Instructor area rendering the LMS plugin's [sv_instructor] shortcode.
 *
 * @package Skillzversity_Theme
 */

get_header();
?>

<section class="page-hero">
	<div class="wrap">
		<?php svtheme_breadcrumb(); ?>
		<span class="eyebrow"><?php esc_html_e( 'Instructor studio', 'skillzversity-theme' ); ?></span>
		<h1><?php esc_html_e( 'Teach, track,', 'skillzversity-theme' ); ?> <span class="grad-text"><?php esc_html_e( 'earn', 'skillzversity-theme' ); ?></span></h1>
		<p class="lead"><?php esc_html_e( 'Build courses, watch your students progress and follow your earnings — all in one studio.', 'skillzversity-theme' ); ?></p>
	</div>
</section>

<section class="section" style="padding-top:var(--s-4)">
	<div class="wrap">
		<?php if ( ! is_user_logged_in() ) : ?>
			<div class="empty-state">
				<div class="empty-ic"><?php svtheme_icon( 'users' ); ?></div>
				<h3><?php esc_html_e( 'Log in to your studio', 'skillzversity-theme' ); ?></h3>
				<p><?php esc_html_e( 'Instructors manage courses, students and payouts from here.', 'skillzversity-theme' ); ?></p>
				<a class="btn btn-accent" href="<?php echo esc_url( wp_login_url( get_permalink() ) ); ?>"><?php esc_html_e( 'Log in', 'skillzversity-theme' ); ?></a>
				<?php if ( get_option( 'users_can_register' ) ) : ?>
					<a class="btn btn-ghost" href="<?php echo esc_url( add_query_arg( 'intent', 'teach', wp_registration_url() ) ); ?>"><?php esc_html_e( 'Apply to teach', 'skillzversity-theme' ); ?></a>
				<?php endif; ?>
			</div>
		<?php elseif ( shortcode_exists( 'sv_instructor' ) ) : ?>
			<?php echo do_shortcode( '[sv_instructor]' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
		<?php else : ?>
			<div class="empty-state">
				<div class="empty-ic"><?php svtheme_icon( 'book' ); ?></div>
				<h3><?php esc_html_e( 'Studio coming online', 'skillzversity-theme' ); ?></h3>
				<p><?php esc_html_e( 'The Skillzversity LMS plugin provides the instructor studio. Activate it to build courses and track earnings here.', 'skillzversity-theme' ); ?></p>
				<a class="btn btn-primary" href="<?php echo esc_url( home_url( '/dashboard/' ) ); ?>"><?php esc_html_e( 'Go to dashboard', 'skillzversity-theme' ); ?></a>
			</div>
		<?php endif; ?>

		<?php
		while ( have_posts() ) :
			the_post();
			if ( trim( get_the_content() ) ) {
				echo '<div class="prose" style="margin-top:var(--s-5)">';
				the_content();
				echo '</div>';
			}
		endwhile;
		?>
	</div>
</section>

<?php
get_footer();
