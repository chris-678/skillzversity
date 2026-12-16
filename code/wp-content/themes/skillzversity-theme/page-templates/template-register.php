<?php
/**
 * Template Name: Register (Create Account)
 * Description: Centered auth card wrapping the LMS registration form.
 *
 * @package Skillzversity_Theme
 */

get_header();
?>

<section class="section" style="background:var(--grad-hero)">
	<div class="wrap">
		<div class="auth-card" data-reveal>
			<div style="text-align:center;margin-bottom:var(--s-3)"><?php svtheme_lockup( 'light', 'brand-lockup-img brand-lockup-img--auth' ); ?></div>

			<?php
			if ( shortcode_exists( 'sv_register_form' ) ) {
				echo do_shortcode( '[sv_register_form]' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- shortcode output is escaped internally.
			} else {
				?>
				<h1><?php esc_html_e( 'Create your free account', 'skillzversity-theme' ); ?></h1>
				<p class="auth-sub"><?php esc_html_e( 'Registration is being set up. Please check back shortly.', 'skillzversity-theme' ); ?></p>
				<p style="display:grid;gap:.6rem">
					<a class="btn btn-accent btn-lg btn-block" href="<?php echo esc_url( wp_login_url( home_url( '/dashboard/' ) ) ); ?>"><?php esc_html_e( 'Log in', 'skillzversity-theme' ); ?></a>
				</p>
				<?php
			}

			while ( have_posts() ) :
				the_post();
				if ( trim( get_the_content() ) ) {
					echo '<div class="prose" style="margin-top:var(--s-4)">';
					the_content();
					echo '</div>';
				}
			endwhile;
			?>
		</div>

		<p style="text-align:center;color:var(--muted);font-size:var(--step--2);margin-top:var(--s-3)">
			<?php esc_html_e( 'Protected by WordPress core authentication. Skillzversity never stores your password in plain text.', 'skillzversity-theme' ); ?>
		</p>
	</div>
</section>

<?php
get_footer();
