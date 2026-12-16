<?php
/**
 * Template Name: Auth (Login / Register)
 * Description: Centered auth card wrapping the WordPress login form.
 *
 * @package Skillzversity_Theme
 */

get_header();

$redirect_to = isset( $_GET['redirect_to'] ) ? esc_url_raw( wp_unslash( $_GET['redirect_to'] ) ) : home_url( '/dashboard/' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
$failed      = isset( $_GET['login'] ) && 'failed' === sanitize_text_field( wp_unslash( $_GET['login'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
?>

<section class="section" style="background:var(--grad-hero)">
	<div class="wrap">
		<div class="auth-card" data-reveal>
			<div style="text-align:center;margin-bottom:var(--s-3)"><?php svtheme_lockup( 'light', 'brand-lockup-img brand-lockup-img--auth' ); ?></div>

			<?php if ( is_user_logged_in() ) : ?>
				<?php $user = wp_get_current_user(); ?>
				<h1><?php esc_html_e( 'You are signed in', 'skillzversity-theme' ); ?></h1>
				<p class="auth-sub">
					<?php
					printf(
						/* translators: %s: user display name. */
						esc_html__( 'Welcome back, %s. Your courses are ready when you are.', 'skillzversity-theme' ),
						esc_html( $user->display_name )
					);
					?>
				</p>
				<p style="display:grid;gap:.6rem">
					<a class="btn btn-accent btn-lg btn-block" href="<?php echo esc_url( home_url( '/dashboard/' ) ); ?>"><?php esc_html_e( 'Go to my dashboard', 'skillzversity-theme' ); ?></a>
					<a class="btn btn-ghost btn-block" href="<?php echo esc_url( wp_logout_url( home_url( '/' ) ) ); ?>"><?php esc_html_e( 'Log out', 'skillzversity-theme' ); ?></a>
				</p>
			<?php else : ?>
				<h1><?php esc_html_e( 'Welcome back', 'skillzversity-theme' ); ?></h1>
				<p class="auth-sub"><?php esc_html_e( 'Log in to continue learning where you left off.', 'skillzversity-theme' ); ?></p>

				<?php if ( $failed ) : ?>
					<p class="sv-alert error" role="alert"><?php esc_html_e( 'That username or password did not match. Please try again.', 'skillzversity-theme' ); ?></p>
				<?php endif; ?>

				<?php
				wp_login_form(
					array(
						'redirect'       => $redirect_to,
						'label_username' => __( 'Username or email', 'skillzversity-theme' ),
						'label_password' => __( 'Password', 'skillzversity-theme' ),
						'label_remember' => __( 'Remember me', 'skillzversity-theme' ),
						'label_log_in'   => __( 'Log in', 'skillzversity-theme' ),
						'id_submit'      => 'sv-login-submit',
					)
				);
				?>

				<div class="auth-links">
					<a href="<?php echo esc_url( wp_lostpassword_url() ); ?>"><?php esc_html_e( 'Forgot password?', 'skillzversity-theme' ); ?></a>
				</div>

				<?php if ( get_option( 'users_can_register' ) ) : ?>
					<div class="auth-create">
						<p><?php esc_html_e( 'New to Skillzversity?', 'skillzversity-theme' ); ?></p>
						<a class="btn btn-ghost btn-block" href="<?php echo esc_url( wp_registration_url() ); ?>"><?php esc_html_e( 'Create an account', 'skillzversity-theme' ); ?></a>
					</div>
				<?php endif; ?>
			<?php endif; ?>

			<?php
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
