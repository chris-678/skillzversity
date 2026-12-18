<?php
/**
 * Site header: glass sticky bar, primary nav, search, dark toggle,
 * account links and the mobile drawer.
 *
 * @package Skillzversity_Theme
 */
?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="theme-color" content="#0A1F44">
	<?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
<?php wp_body_open(); ?>
<a class="skip-link" href="#main"><?php esc_html_e( 'Skip to content', 'skillzversity-theme' ); ?></a>

<header class="site-header" id="site-header">
	<div class="wrap header-inner">
		<?php svtheme_brand(); ?>

		<nav class="primary-nav" aria-label="<?php esc_attr_e( 'Primary', 'skillzversity-theme' ); ?>">
			<?php
			if ( has_nav_menu( 'primary' ) ) {
				wp_nav_menu(
					array(
						'theme_location' => 'primary',
						'container'      => false,
						'depth'          => 2,
					)
				);
			} else {
				$courses_url = get_post_type_archive_link( 'sv_course' ) ? get_post_type_archive_link( 'sv_course' ) : home_url( '/courses/' );
				echo '<ul>';
				echo '<li><a href="' . esc_url( $courses_url ) . '">' . esc_html__( 'Courses', 'skillzversity-theme' ) . '</a></li>';
				echo '<li class="menu-item-has-children"><a href="' . esc_url( home_url( '/articles/' ) ) . '">' . esc_html__( 'Articles', 'skillzversity-theme' ) . '</a><ul class="sub-menu">';
				foreach ( svtheme_article_categories() as $sv_fallback_cat ) {
					echo '<li><a href="' . esc_url( get_category_link( $sv_fallback_cat ) ) . '">' . esc_html( $sv_fallback_cat->name ) . '</a></li>';
				}
				echo '<li><a href="' . esc_url( home_url( '/articles/' ) ) . '">' . esc_html__( 'All Articles', 'skillzversity-theme' ) . '</a></li></ul></li>';
				echo '<li><a href="' . esc_url( home_url( '/#categories' ) ) . '">' . esc_html__( 'Categories', 'skillzversity-theme' ) . '</a></li>';
				echo '<li><a href="' . esc_url( home_url( '/#why' ) ) . '">' . esc_html__( 'Why Skillzversity', 'skillzversity-theme' ) . '</a></li>';
				echo '<li><a href="' . esc_url( home_url( '/#faq' ) ) . '">' . esc_html__( 'FAQ', 'skillzversity-theme' ) . '</a></li>';
				echo '</ul>';
			}
			?>
		</nav>

		<div class="header-actions">
			<?php
			// Start Learning: new visitors create an account first;
			// signed-in learners go straight to the catalogue.
			$sv_courses_url = get_post_type_archive_link( 'sv_course' ) ? get_post_type_archive_link( 'sv_course' ) : home_url( '/courses/' );
			$sv_cta_url     = ( ! is_user_logged_in() && get_option( 'users_can_register' ) ) ? wp_registration_url() : $sv_courses_url;
			?>
			<?php if ( function_exists( 'divisero_switcher' ) ) : ?>
				<div class="sv-currency-switcher"><?php echo divisero_switcher( array( 'style' => 'dropdown', 'show_flag' => true, 'show_code' => true, 'show_symbol' => true, 'show_name' => false ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Divisero returns sanitised switcher HTML. ?></div>
			<?php endif; ?>
			<a class="icon-btn" href="<?php echo esc_url( get_post_type_archive_link( 'sv_course' ) ? get_post_type_archive_link( 'sv_course' ) : home_url( '/courses/' ) ); ?>" aria-label="<?php esc_attr_e( 'Search courses', 'skillzversity-theme' ); ?>">
				<?php svtheme_icon( 'search' ); ?>
			</a>
			<button class="icon-btn theme-toggle" type="button" data-theme-toggle aria-label="<?php esc_attr_e( 'Toggle dark mode', 'skillzversity-theme' ); ?>" aria-pressed="false">
				<span class="icon-moon"><?php svtheme_icon( 'moon' ); ?></span>
				<span class="icon-sun"><?php svtheme_icon( 'sun' ); ?></span>
			</button>
			<?php if ( function_exists( 'WC' ) ) : ?>
				<a class="icon-btn sv-cart-link" href="<?php echo esc_url( wc_get_cart_url() ); ?>" aria-label="<?php esc_attr_e( 'View your cart', 'skillzversity-theme' ); ?>">
					<?php svtheme_icon( 'cart' ); ?>
					<?php echo svtheme_cart_count_badge(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- badge HTML is escaped in svtheme_cart_count_badge(). ?>
				</a>
			<?php endif; ?>
			<?php if ( is_user_logged_in() ) : ?>
				<?php $sv_user = wp_get_current_user(); ?>
				<div class="account-menu" data-account-menu>
					<button class="account-btn" type="button" data-account-toggle aria-haspopup="menu" aria-expanded="false" aria-controls="account-dropdown" aria-label="<?php echo esc_attr( sprintf( __( 'Account menu for %s', 'skillzversity-theme' ), $sv_user->display_name ) ); ?>">
						<?php svtheme_account_avatar( $sv_user, 64 ); ?>
						<span class="account-name"><?php echo esc_html( svtheme_user_first_name( $sv_user ) ); ?></span>
						<svg class="account-caret" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
					</button>
					<div class="account-dropdown" id="account-dropdown" role="menu" data-account-dropdown hidden>
						<div class="account-dropdown-head">
							<?php svtheme_account_avatar( $sv_user, 80 ); ?>
							<span class="account-dropdown-id">
								<strong><?php echo esc_html( $sv_user->display_name ); ?></strong>
								<span><?php echo esc_html( $sv_user->user_email ); ?></span>
							</span>
						</div>
						<a role="menuitem" href="<?php echo esc_url( home_url( '/dashboard/' ) ); ?>"><?php esc_html_e( 'My Dashboard', 'skillzversity-theme' ); ?></a>
						<a role="menuitem" href="<?php echo esc_url( home_url( '/dashboard/#my-courses' ) ); ?>"><?php esc_html_e( 'My Courses', 'skillzversity-theme' ); ?></a>
						<a role="menuitem" href="<?php echo esc_url( home_url( '/settings/' ) ); ?>"><?php esc_html_e( 'Settings', 'skillzversity-theme' ); ?></a>
						<a role="menuitem" class="account-logout" href="<?php echo esc_url( wp_logout_url( home_url( '/' ) ) ); ?>"><?php esc_html_e( 'Log out', 'skillzversity-theme' ); ?></a>
					</div>
				</div>
			<?php else : ?>
				<a class="header-account" href="<?php echo esc_url( wp_login_url( get_permalink() ? get_permalink() : home_url( '/' ) ) ); ?>"><?php esc_html_e( 'Log in', 'skillzversity-theme' ); ?></a>
			<?php endif; ?>
			<a class="btn btn-accent btn-sm header-cta" href="<?php echo esc_url( $sv_cta_url ); ?>">
				<?php esc_html_e( 'Start Learning', 'skillzversity-theme' ); ?>
			</a>
			<button class="icon-btn nav-toggle" type="button" data-drawer-open aria-label="<?php esc_attr_e( 'Open menu', 'skillzversity-theme' ); ?>" aria-expanded="false" aria-controls="mobile-drawer">
				<?php svtheme_icon( 'menu' ); ?>
			</button>
		</div>
	</div>
</header>

<div class="drawer-backdrop" data-drawer-close aria-hidden="true"></div>
<aside class="drawer" id="mobile-drawer" aria-label="<?php esc_attr_e( 'Mobile menu', 'skillzversity-theme' ); ?>" aria-hidden="true">
	<div class="drawer-head">
		<?php svtheme_brand(); ?>
		<button class="icon-btn" type="button" data-drawer-close aria-label="<?php esc_attr_e( 'Close menu', 'skillzversity-theme' ); ?>">
			<?php svtheme_icon( 'close' ); ?>
		</button>
	</div>
	<?php if ( is_user_logged_in() ) : ?>
		<?php $sv_drawer_user = wp_get_current_user(); ?>
		<div class="drawer-account">
			<div class="drawer-account-id">
				<?php svtheme_account_avatar( $sv_drawer_user, 96 ); ?>
				<span class="drawer-account-meta">
					<strong><?php echo esc_html( $sv_drawer_user->display_name ); ?></strong>
					<span><?php echo esc_html( $sv_drawer_user->user_email ); ?></span>
				</span>
			</div>
			<nav class="drawer-account-nav" aria-label="<?php esc_attr_e( 'Account', 'skillzversity-theme' ); ?>">
				<a href="<?php echo esc_url( home_url( '/dashboard/' ) ); ?>"><?php esc_html_e( 'My Dashboard', 'skillzversity-theme' ); ?></a>
				<a href="<?php echo esc_url( home_url( '/dashboard/#my-courses' ) ); ?>"><?php esc_html_e( 'My Courses', 'skillzversity-theme' ); ?></a>
				<a href="<?php echo esc_url( home_url( '/settings/' ) ); ?>"><?php esc_html_e( 'Settings', 'skillzversity-theme' ); ?></a>
				<?php if ( function_exists( 'WC' ) ) : ?>
					<a class="drawer-cart" href="<?php echo esc_url( wc_get_cart_url() ); ?>"><?php esc_html_e( 'My Cart', 'skillzversity-theme' ); ?> <?php echo svtheme_cart_count_badge(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- badge HTML is escaped in svtheme_cart_count_badge(). ?></a>
				<?php endif; ?>
				<a class="drawer-logout" href="<?php echo esc_url( wp_logout_url( home_url( '/' ) ) ); ?>"><?php esc_html_e( 'Log out', 'skillzversity-theme' ); ?></a>
			</nav>
		</div>
	<?php endif; ?>
	<nav aria-label="<?php esc_attr_e( 'Mobile', 'skillzversity-theme' ); ?>">
		<?php
		if ( has_nav_menu( 'primary' ) ) {
			wp_nav_menu(
				array(
					'theme_location' => 'primary',
					'container'      => false,
					'depth'          => 2,
				)
			);
		} else {
			$courses_url = get_post_type_archive_link( 'sv_course' ) ? get_post_type_archive_link( 'sv_course' ) : home_url( '/courses/' );
			echo '<ul>';
			echo '<li><a href="' . esc_url( $courses_url ) . '">' . esc_html__( 'Courses', 'skillzversity-theme' ) . '</a></li>';
			echo '<li class="menu-item-has-children"><a href="' . esc_url( home_url( '/articles/' ) ) . '">' . esc_html__( 'Articles', 'skillzversity-theme' ) . '</a><ul class="sub-menu">';
			foreach ( svtheme_article_categories() as $sv_fallback_cat ) {
				echo '<li><a href="' . esc_url( get_category_link( $sv_fallback_cat ) ) . '">' . esc_html( $sv_fallback_cat->name ) . '</a></li>';
			}
			echo '<li><a href="' . esc_url( home_url( '/articles/' ) ) . '">' . esc_html__( 'All Articles', 'skillzversity-theme' ) . '</a></li></ul></li>';
			echo '<li><a href="' . esc_url( home_url( '/#categories' ) ) . '">' . esc_html__( 'Categories', 'skillzversity-theme' ) . '</a></li>';
			echo '<li><a href="' . esc_url( home_url( '/#why' ) ) . '">' . esc_html__( 'Why Skillzversity', 'skillzversity-theme' ) . '</a></li>';
			echo '<li><a href="' . esc_url( home_url( '/#faq' ) ) . '">' . esc_html__( 'FAQ', 'skillzversity-theme' ) . '</a></li>';
			echo '</ul>';
		}
		?>
	</nav>
	<div class="drawer-foot">
		<?php if ( function_exists( 'divisero_switcher' ) ) : ?>
			<div class="sv-currency-switcher sv-currency-switcher--drawer"><?php echo divisero_switcher( array( 'style' => 'dropdown', 'show_flag' => true, 'show_code' => true, 'show_symbol' => true, 'show_name' => true ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Divisero returns sanitised switcher HTML. ?></div>
		<?php endif; ?>
		<a class="btn btn-accent btn-block" href="<?php echo esc_url( $sv_cta_url ); ?>"><?php esc_html_e( 'Start Learning', 'skillzversity-theme' ); ?></a>
		<?php if ( ! is_user_logged_in() ) : ?>
			<a class="btn btn-ghost btn-block" href="<?php echo esc_url( wp_login_url( home_url( '/dashboard/' ) ) ); ?>"><?php esc_html_e( 'Log in', 'skillzversity-theme' ); ?></a>
			<?php if ( get_option( 'users_can_register' ) ) : ?>
				<a class="btn btn-ghost btn-block" href="<?php echo esc_url( wp_registration_url() ); ?>"><?php esc_html_e( 'Create free account', 'skillzversity-theme' ); ?></a>
			<?php endif; ?>
		<?php endif; ?>
	</div>
</aside>

<main id="main" class="site-main">
