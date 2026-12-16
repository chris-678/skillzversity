<?php
/**
 * Site footer: brand, course categories, company links, newsletter.
 *
 * @package Skillzversity_Theme
 */
$courses_url = get_post_type_archive_link( 'sv_course' ) ? get_post_type_archive_link( 'sv_course' ) : home_url( '/courses/' );
$cat_terms   = get_terms(
	array(
		'taxonomy'   => 'sv_course_category',
		'hide_empty' => false,
		'number'     => 6,
	)
);

// Verified Skillzversity social profiles (checked 2026-12-15).
$sv_socials = array(
	array(
		'label' => __( 'Skillzversity on Facebook', 'skillzversity-theme' ),
		'url'   => 'https://www.facebook.com/skillzversity',
		'path'  => 'M22 12a10 10 0 1 0-11.6 9.9v-7H7.9V12h2.5V9.8c0-2.5 1.5-3.9 3.8-3.9 1.1 0 2.2.2 2.2.2v2.5h-1.3c-1.2 0-1.6.8-1.6 1.6V12h2.8l-.4 2.9h-2.4v7A10 10 0 0 0 22 12z',
	),
	array(
		'label' => __( 'Skillzversity on Instagram', 'skillzversity-theme' ),
		'url'   => 'https://www.instagram.com/skillzversity_/',
		'path'  => 'M12 2.2c3.2 0 3.6 0 4.9.1 3.3.1 4.8 1.7 4.9 4.9.1 1.3.1 1.6.1 4.8s0 3.6-.1 4.8c-.1 3.2-1.7 4.8-4.9 4.9-1.3.1-1.6.1-4.9.1s-3.6 0-4.8-.1c-3.3-.1-4.8-1.7-4.9-4.9C2.2 15.6 2.2 15.2 2.2 12s0-3.6.1-4.8C2.4 4 4 2.4 7.2 2.3 8.4 2.2 8.8 2.2 12 2.2zm0 3.6a6.2 6.2 0 1 0 0 12.4 6.2 6.2 0 0 0 0-12.4zm0 10.2a4 4 0 1 1 0-8 4 4 0 0 1 0 8zm6.4-11.8a1.4 1.4 0 1 0 0 2.9 1.4 1.4 0 0 0 0-2.9z',
	),
	array(
		'label' => __( 'Skillzversity on X', 'skillzversity-theme' ),
		'url'   => 'https://x.com/SKILLZVERS36774',
		'path'  => 'M18.9 2H22l-6.8 7.8L23.2 22h-6.3l-4.9-6.4L6.4 22H3.2l7.3-8.3L2.8 2h6.4l4.4 5.9L18.9 2zm-1.1 18h1.7L7.1 3.9H5.3L17.8 20z',
	),
	array(
		'label' => __( 'Skillzversity on LinkedIn', 'skillzversity-theme' ),
		'url'   => 'https://www.linkedin.com/company/skillzversity/',
		'path'  => 'M20.4 20.5h-3.6v-5.6c0-1.3 0-3-1.9-3s-2.1 1.4-2.1 2.9v5.7H9.3V9h3.4v1.6h.1c.5-.9 1.7-1.9 3.4-1.9 3.6 0 4.3 2.4 4.3 5.5v6.3zM5.3 7.4a2.1 2.1 0 1 1 0-4.2 2.1 2.1 0 0 1 0 4.2zM7.1 20.5H3.5V9h3.6v11.5z',
	),
	array(
		'label' => __( 'Skillzversity on YouTube', 'skillzversity-theme' ),
		'url'   => 'https://www.youtube.com/@skillzversity-on',
		'path'  => 'M23.5 6.2a3 3 0 0 0-2.1-2.1C19.5 3.5 12 3.5 12 3.5s-7.5 0-9.4.6A3 3 0 0 0 .5 6.2 31.3 31.3 0 0 0 0 12a31.3 31.3 0 0 0 .5 5.8 3 3 0 0 0 2.1 2.1c1.9.6 9.4.6 9.4.6s7.5 0 9.4-.6a3 3 0 0 0 2.1-2.1A31.3 31.3 0 0 0 24 12a31.3 31.3 0 0 0-.5-5.8zM9.6 15.6V8.4L15.8 12l-6.2 3.6z',
	),
	array(
		'label' => __( 'Skillzversity on Telegram', 'skillzversity-theme' ),
		'url'   => 'https://t.me/+BQioNHPw1a03ZDM0',
		'path'  => 'M21.9 4.4 18.8 19c-.2 1-.8 1.2-1.7.8l-4.7-3.5-2.3 2.2c-.3.3-.5.5-1 .5l.3-4.8L18 6.3c.4-.3-.1-.5-.6-.2L6.6 13 2 11.6c-1-.3-1-1 .2-1.5L20.3 3c.8-.3 1.6.2 1.6 1.4z',
	),
	array(
		'label' => __( 'Skillzversity on Discord', 'skillzversity-theme' ),
		'url'   => 'https://discord.gg/GhXTtCu7x',
		'path'  => 'M20.317 4.37a19.79 19.79 0 0 0-4.885-1.515.074.074 0 0 0-.079.037c-.21.375-.444.864-.608 1.25a18.27 18.27 0 0 0-5.487 0 12.64 12.64 0 0 0-.617-1.25.077.077 0 0 0-.079-.037A19.736 19.736 0 0 0 3.677 4.37a.07.07 0 0 0-.032.027C.533 9.046-.32 13.58.099 18.057a.082.082 0 0 0 .031.057 19.9 19.9 0 0 0 5.993 3.03.078.078 0 0 0 .084-.028c.462-.63.874-1.295 1.226-1.994a.076.076 0 0 0-.041-.106 13.107 13.107 0 0 1-1.872-.892.077.077 0 0 1-.008-.128c.126-.094.252-.192.372-.291a.074.074 0 0 1 .078-.01c3.928 1.793 8.18 1.793 12.062 0a.074.074 0 0 1 .078.01c.12.099.246.198.373.292a.077.077 0 0 1-.006.127 12.3 12.3 0 0 1-1.873.892.077.077 0 0 0-.041.107c.36.698.772 1.362 1.225 1.993a.076.076 0 0 0 .084.028 19.84 19.84 0 0 0 6.002-3.03.077.077 0 0 0 .032-.054c.5-5.177-.838-9.674-3.549-13.66a.061.061 0 0 0-.031-.03zM8.02 15.33c-1.183 0-2.157-1.085-2.157-2.419 0-1.333.956-2.419 2.157-2.419 1.21 0 2.176 1.096 2.157 2.42 0 1.333-.956 2.418-2.157 2.418zm7.975 0c-1.183 0-2.157-1.085-2.157-2.419 0-1.333.955-2.419 2.157-2.419 1.21 0 2.176 1.096 2.157 2.42 0 1.333-.946 2.418-2.157 2.418z',
	),
);
?>
</main>

<footer class="site-footer">
	<div class="wrap">
		<?php if ( is_active_sidebar( 'footer-widgets' ) ) : ?>
			<div class="footer-widgets grid grid-3" style="padding-top:var(--s-5)">
				<?php dynamic_sidebar( 'footer-widgets' ); ?>
			</div>
		<?php endif; ?>

		<div class="footer-main">
			<div class="footer-brand">
				<?php svtheme_brand( 'dark' ); ?>
				<p><?php esc_html_e( 'A hub for AI and data analytics built around productivity. Real instructors show you how to put AI and data to work. Learn at your pace, from anywhere.', 'skillzversity-theme' ); ?></p>
				<div class="footer-social" role="list" aria-label="<?php esc_attr_e( 'Skillzversity on social media', 'skillzversity-theme' ); ?>">
					<?php foreach ( $sv_socials as $sv_social ) : ?>
						<a role="listitem" href="<?php echo esc_url( $sv_social['url'] ); ?>" target="_blank" rel="noopener" aria-label="<?php echo esc_attr( $sv_social['label'] ); ?>"><svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="<?php echo esc_attr( $sv_social['path'] ); ?>"/></svg></a>
					<?php endforeach; ?>
				</div>
			</div>

			<nav class="footer-col" aria-label="<?php esc_attr_e( 'Course categories', 'skillzversity-theme' ); ?>">
				<h3><?php esc_html_e( 'Course categories', 'skillzversity-theme' ); ?></h3>
				<ul>
					<?php if ( $cat_terms && ! is_wp_error( $cat_terms ) ) : ?>
						<?php foreach ( $cat_terms as $term ) : ?>
							<li><a href="<?php echo esc_url( get_term_link( $term ) ); ?>"><?php echo esc_html( $term->name ); ?></a></li>
						<?php endforeach; ?>
					<?php else : ?>
						<li><a href="<?php echo esc_url( $courses_url ); ?>"><?php esc_html_e( 'All courses', 'skillzversity-theme' ); ?></a></li>
					<?php endif; ?>
					<li><a href="<?php echo esc_url( $courses_url ); ?>"><?php esc_html_e( 'Browse all courses', 'skillzversity-theme' ); ?></a></li>
				</ul>
			</nav>

			<nav class="footer-col" aria-label="<?php esc_attr_e( 'Company', 'skillzversity-theme' ); ?>">
				<h3><?php esc_html_e( 'Company', 'skillzversity-theme' ); ?></h3>
				<?php if ( has_nav_menu( 'footer' ) ) : ?>
					<?php
					wp_nav_menu(
						array(
							'theme_location' => 'footer',
							'container'      => false,
							'depth'          => 1,
						)
					);
					?>
				<?php else : ?>
					<ul>
						<li><a href="<?php echo esc_url( home_url( '/#why' ) ); ?>"><?php esc_html_e( 'Why Skillzversity', 'skillzversity-theme' ); ?></a></li>
						<li><a href="<?php echo esc_url( home_url( '/#ai' ) ); ?>"><?php esc_html_e( 'AI-powered learning', 'skillzversity-theme' ); ?></a></li>
						<li><a href="<?php echo esc_url( home_url( '/teach/' ) ); ?>"><?php esc_html_e( 'Teach on Skillzversity', 'skillzversity-theme' ); ?></a></li>
						<li><a href="<?php echo esc_url( home_url( '/#faq' ) ); ?>"><?php esc_html_e( 'FAQ', 'skillzversity-theme' ); ?></a></li>
						<li><a href="<?php echo esc_url( home_url( '/dashboard/' ) ); ?>"><?php esc_html_e( 'My Dashboard', 'skillzversity-theme' ); ?></a></li>
					</ul>
				<?php endif; ?>
			</nav>

			<nav class="footer-col" aria-label="<?php esc_attr_e( 'Articles', 'skillzversity-theme' ); ?>">
				<h3><?php esc_html_e( 'Articles', 'skillzversity-theme' ); ?></h3>
				<ul>
					<li><a href="<?php echo esc_url( home_url( '/articles/' ) ); ?>"><?php esc_html_e( 'All Articles', 'skillzversity-theme' ); ?></a></li>
					<?php foreach ( svtheme_article_categories() as $sv_article_cat ) : ?>
						<li><a href="<?php echo esc_url( get_category_link( $sv_article_cat ) ); ?>"><?php echo esc_html( $sv_article_cat->name ); ?></a></li>
					<?php endforeach; ?>
				</ul>
			</nav>

			<div class="footer-col">
				<h3><?php esc_html_e( 'Stay in the loop', 'skillzversity-theme' ); ?></h3>
				<p style="color:#93A4C8;font-size:var(--step--1);margin:0"><?php esc_html_e( 'One short email a week: new courses, free lessons and career tips. No spam, ever.', 'skillzversity-theme' ); ?></p>
				<form class="newsletter-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-newsletter>
					<input type="hidden" name="action" value="sv_newsletter">
					<?php wp_nonce_field( 'sv_newsletter', 'sv_newsletter_nonce' ); ?>
					<label class="screen-reader-text" for="sv-newsletter-email"><?php esc_html_e( 'Email address', 'skillzversity-theme' ); ?></label>
					<input type="email" id="sv-newsletter-email" name="sv_newsletter_email" placeholder="<?php esc_attr_e( 'you@example.com', 'skillzversity-theme' ); ?>" required autocomplete="email">
					<button class="btn btn-accent btn-sm" type="submit"><?php esc_html_e( 'Join', 'skillzversity-theme' ); ?></button>
				</form>
				<p class="newsletter-msg" data-newsletter-msg aria-live="polite">
					<?php
					if ( isset( $_GET['sv_subscribed'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
						echo '1' === sanitize_text_field( wp_unslash( $_GET['sv_subscribed'] ) ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
							? esc_html__( 'You are on the list. Welcome to Skillzversity!', 'skillzversity-theme' )
							: esc_html__( 'Please enter a valid email address.', 'skillzversity-theme' );
					}
					?>
				</p>
			</div>
		</div>

		<div class="footer-bar">
			<span>
				<?php
				printf(
					/* translators: 1: year, 2: site name. */
					esc_html__( '© %1$s %2$s. All rights reserved.', 'skillzversity-theme' ),
					esc_html( gmdate( 'Y' ) ),
					esc_html( get_bloginfo( 'name' ) )
				);
				?>
			</span>
			<span><?php esc_html_e( 'Tip: use the moon icon in the header to switch between light and dark mode.', 'skillzversity-theme' ); ?></span>
			<span><a href="#" data-sv-fb-open><?php esc_html_e( 'Send feedback', 'skillzversity-theme' ); ?></a></span>
		</div>
	</div>
</footer>

<button class="back-to-top" type="button" data-back-to-top aria-label="<?php esc_attr_e( 'Back to top', 'skillzversity-theme' ); ?>">
	<?php svtheme_icon( 'arrow-up' ); ?>
</button>
<div class="toast" data-toast role="status" aria-live="polite"></div>

<?php wp_footer(); ?>
</body>
</html>
