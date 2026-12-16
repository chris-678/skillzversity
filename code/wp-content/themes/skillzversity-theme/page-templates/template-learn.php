<?php
/**
 * Template Name: Learning Player
 * Description: Minimal-chrome player shell rendering the LMS plugin's [sv_learn] shortcode.
 *
 * @package Skillzversity_Theme
 */

$course_id   = isset( $_GET['course_id'] ) ? absint( wp_unslash( $_GET['course_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
$course_name = $course_id ? get_the_title( $course_id ) : '';
?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="theme-color" content="#0A1F44">
	<?php wp_head(); ?>
</head>
<body <?php body_class( 'sv-learn-page' ); ?>>
<?php wp_body_open(); ?>
<a class="skip-link" href="#learn-main"><?php esc_html_e( 'Skip to lesson', 'skillzversity-theme' ); ?></a>

<div class="learn-shell">
	<header class="learn-topbar">
		<?php svtheme_brand( 'dark' ); ?>
		<?php if ( $course_name ) : ?>
			<span class="learn-course-title" title="<?php echo esc_attr( $course_name ); ?>"><?php echo esc_html( $course_name ); ?></span>
		<?php endif; ?>
		<span class="spacer"></span>
		<button class="icon-btn theme-toggle" type="button" data-theme-toggle aria-label="<?php esc_attr_e( 'Toggle dark mode', 'skillzversity-theme' ); ?>" aria-pressed="false">
			<span class="icon-moon"><?php svtheme_icon( 'moon' ); ?></span>
			<span class="icon-sun"><?php svtheme_icon( 'sun' ); ?></span>
		</button>
		<a class="learn-exit" href="<?php echo esc_url( home_url( '/dashboard/' ) ); ?>"><?php esc_html_e( 'Exit to dashboard', 'skillzversity-theme' ); ?></a>
	</header>

	<main id="learn-main">
		<?php if ( ! is_user_logged_in() ) : ?>
			<section class="section">
				<div class="wrap-narrow">
					<div class="empty-state">
						<div class="empty-ic"><?php svtheme_icon( 'lock' ); ?></div>
						<h3><?php esc_html_e( 'Log in to start learning', 'skillzversity-theme' ); ?></h3>
						<p><?php esc_html_e( 'Your lessons, AI help and progress tracking are waiting inside your account.', 'skillzversity-theme' ); ?></p>
						<a class="btn btn-accent" href="<?php echo esc_url( wp_login_url( get_permalink() ) ); ?>"><?php esc_html_e( 'Log in', 'skillzversity-theme' ); ?></a>
					</div>
				</div>
			</section>
		<?php elseif ( shortcode_exists( 'sv_learn' ) ) : ?>
			<?php
			$atts = $course_id ? ' course_id="' . $course_id . '"' : '';
			echo do_shortcode( '[sv_learn' . $atts . ']' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			?>
		<?php else : ?>
			<section class="section">
				<div class="wrap-narrow">
					<div class="empty-state">
						<div class="empty-ic"><?php svtheme_icon( 'play' ); ?></div>
						<h3><?php esc_html_e( 'Player coming online', 'skillzversity-theme' ); ?></h3>
						<p><?php esc_html_e( 'The Skillzversity LMS plugin provides the learning player. Activate it and your enrolled lessons will play here.', 'skillzversity-theme' ); ?></p>
						<a class="btn btn-primary" href="<?php echo esc_url( home_url( '/dashboard/' ) ); ?>"><?php esc_html_e( 'Go to dashboard', 'skillzversity-theme' ); ?></a>
					</div>
				</div>
			</section>
		<?php endif; ?>
	</main>
</div>

<?php wp_footer(); ?>
</body>
</html>
