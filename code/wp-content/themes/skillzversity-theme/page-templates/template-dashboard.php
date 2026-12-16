<?php
/**
 * Template Name: Student Dashboard
 * Description: Full-width dashboard rendering the LMS plugin's [sv_dashboard] shortcode.
 *
 * @package Skillzversity_Theme
 */

get_header();
?>

<section class="page-hero">
	<div class="wrap">
		<?php svtheme_breadcrumb(); ?>
		<span class="eyebrow"><?php esc_html_e( 'My learning', 'skillzversity-theme' ); ?></span>
		<h1>
			<?php
			if ( is_user_logged_in() ) {
				$user = wp_get_current_user();
				printf(
					/* translators: %s: user first/display name. */
					esc_html__( 'Welcome back, %s', 'skillzversity-theme' ),
					esc_html( $user->first_name ? $user->first_name : $user->display_name )
				);
			} else {
				the_title();
			}
			?>
		</h1>
		<p class="lead"><?php esc_html_e( 'Pick up where you left off, track your progress and collect your certificates.', 'skillzversity-theme' ); ?></p>
		<?php // Account actions (Settings / Log out) live in the header account menu + mobile drawer, not the hero. ?>
	</div>
</section>

<section class="section" style="padding-top:var(--s-4)">
	<div class="wrap">
		<?php if ( ! is_user_logged_in() ) : ?>
			<div class="empty-state">
				<div class="empty-ic"><?php svtheme_icon( 'lock' ); ?></div>
				<h3><?php esc_html_e( 'Log in to see your dashboard', 'skillzversity-theme' ); ?></h3>
				<p><?php esc_html_e( 'Your courses, progress and certificates live here once you are signed in.', 'skillzversity-theme' ); ?></p>
				<a class="btn btn-accent" href="<?php echo esc_url( wp_login_url( get_permalink() ) ); ?>"><?php esc_html_e( 'Log in', 'skillzversity-theme' ); ?></a>
				<?php if ( get_option( 'users_can_register' ) ) : ?>
					<a class="btn btn-ghost" href="<?php echo esc_url( wp_registration_url() ); ?>"><?php esc_html_e( 'Create free account', 'skillzversity-theme' ); ?></a>
				<?php endif; ?>
			</div>
		<?php elseif ( shortcode_exists( 'sv_dashboard' ) ) : ?>
			<?php echo do_shortcode( '[sv_dashboard show_header="0"]' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
		<?php else : ?>
			<div class="empty-state">
				<div class="empty-ic"><?php svtheme_icon( 'chart' ); ?></div>
				<h3><?php esc_html_e( 'Dashboard coming online', 'skillzversity-theme' ); ?></h3>
				<p><?php esc_html_e( 'The Skillzversity LMS plugin provides your dashboard. Activate it to see your enrolled courses and progress here.', 'skillzversity-theme' ); ?></p>
				<a class="btn btn-primary" href="<?php echo esc_url( get_post_type_archive_link( 'sv_course' ) ? get_post_type_archive_link( 'sv_course' ) : home_url( '/courses/' ) ); ?>"><?php esc_html_e( 'Explore courses', 'skillzversity-theme' ); ?></a>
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
