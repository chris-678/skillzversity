<?php
/**
 * Skillzversity LMS — unified settings screen (Tutor-style chrome,
 * Skillzversity brand). Renders SV_Settings registry; saving is AJAX
 * via SV_Settings::ajax_save with dirty-state tracking in sv-settings.js.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_Settings_Render {

	public static function page() {
		if ( ! current_user_can( SV_Settings::CAP ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		SV_Settings::maybe_migrate();
		$tabs     = SV_Settings::tabs();
		$sections = SV_Settings::sections();
		$fields   = SV_Settings::fields();
		$settings = SV_Settings::all();
		$active   = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'general'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $tabs[ $active ] ) ) {
			$active = 'general';
		}
		// Group fields by tab/section.
		$grouped = array();
		foreach ( $fields as $key => $field ) {
			$grouped[ $field['tab'] ][ $field['section'] ][ $key ] = $field;
		}
		?>
		<div class="sv-set wrap" id="sv-settings-app">
			<header class="sv-set__header">
				<h1 class="sv-set__title"><?php esc_html_e( 'Settings', 'skillzversity-lms' ); ?></h1>
				<div class="sv-set__search">
					<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m21 21-4.3-4.3"/></svg>
					<input type="search" id="sv-set-search" placeholder="<?php esc_attr_e( 'Search settings…', 'skillzversity-lms' ); ?>" autocomplete="off" aria-label="<?php esc_attr_e( 'Search settings', 'skillzversity-lms' ); ?>">
					<kbd class="sv-set__kbd">Alt+S</kbd>
					<div class="sv-set__search-results" id="sv-set-search-results" hidden></div>
				</div>
				<button type="button" class="sv-set__save" id="sv-set-save" disabled><?php esc_html_e( 'Save Changes', 'skillzversity-lms' ); ?></button>
			</header>

			<div class="sv-set__body">
				<nav class="sv-set__nav" aria-label="<?php esc_attr_e( 'Settings sections', 'skillzversity-lms' ); ?>">
					<?php foreach ( $tabs as $slug => $tab ) : ?>
						<?php $child = ! empty( $tab['parent'] ); ?>
						<button type="button" class="sv-set__nav-item<?php echo $child ? ' is-child' : ''; ?><?php echo $slug === $active ? ' is-active' : ''; ?>" data-tab="<?php echo esc_attr( $slug ); ?>">
							<?php if ( ! $child ) : ?><?php echo self::icon( $tab['icon'] ?? 'sliders' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php endif; ?>
							<span><?php echo esc_html( $tab['label'] ); ?></span>
						</button>
					<?php endforeach; ?>
				</nav>

				<main class="sv-set__main">
					<form id="sv-set-form" novalidate>
						<?php foreach ( $tabs as $slug => $tab ) : ?>
							<section class="sv-set__tab<?php echo $slug === $active ? ' is-active' : ''; ?>" data-tab-panel="<?php echo esc_attr( $slug ); ?>" <?php echo $slug === $active ? '' : 'hidden'; ?>>
								<div class="sv-set__tab-head">
									<h2><?php echo esc_html( $tab['label'] ); ?></h2>
									<?php if ( 'license' !== $slug ) : ?>
										<button type="button" class="sv-set__reset" data-reset-tab="<?php echo esc_attr( $slug ); ?>">
											<svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M3 12a9 9 0 1 0 3-6.7"/><path d="M3 4v5h5"/></svg>
											<?php esc_html_e( 'Reset to Default', 'skillzversity-lms' ); ?>
										</button>
									<?php endif; ?>
								</div>
								<?php if ( 'certificate' === $slug ) : ?>
									<div class="sv-set__inner-tabs" role="tablist">
										<button type="button" class="is-active" data-inner-tab="templates"><?php esc_html_e( 'All Certificates', 'skillzversity-lms' ); ?></button>
										<button type="button" data-inner-tab="settings"><?php esc_html_e( 'Certificate Settings', 'skillzversity-lms' ); ?></button>
									</div>
								<?php endif; ?>
								<?php foreach ( ( $sections[ $slug ] ?? array() ) as $section_key => $section_label ) : ?>
									<?php $section_fields = $grouped[ $slug ][ $section_key ] ?? array(); ?>
									<?php if ( empty( $section_fields ) ) { continue; } ?>
									<div class="sv-set__section"<?php echo 'certificate' === $slug ? ' data-inner-panel="' . esc_attr( $section_key ) . '"' . ( 'settings' === $section_key ? ' hidden' : '' ) : ''; ?>>
										<h3 class="sv-set__section-title"><?php echo esc_html( $section_label ); ?></h3>
										<div class="sv-set__card">
											<?php foreach ( $section_fields as $key => $field ) : ?>
												<?php self::render_field( $key, $field, $settings[ $key ] ?? ( $field['default'] ?? null ) ); ?>
											<?php endforeach; ?>
										</div>
									</div>
								<?php endforeach; ?>
							</section>
						<?php endforeach; ?>
					</form>
					<p class="sv-set__noresults" id="sv-set-noresults" hidden><?php esc_html_e( 'No settings match your search.', 'skillzversity-lms' ); ?></p>
				</main>
			</div>
			<div class="sv-set__toast" id="sv-set-toast" role="status" aria-live="polite" hidden></div>
		</div>
		<?php
	}

	// ---------------------------------------------------------------------
	// Field rendering
	// ---------------------------------------------------------------------

	public static function render_field( $key, $field, $value ) {
		$type   = $field['type'] ?? 'text';
		$label  = $field['label'] ?? $key;
		$desc   = $field['desc'] ?? '';
		$search = strtolower( $label . ' ' . $desc );
		$wide   = in_array( $type, array( 'custom', 'textarea', 'html' ), true ) || ! empty( $field['wide'] );
		?>
		<div class="sv-set__row<?php echo $wide ? ' is-wide' : ''; ?>" data-field="<?php echo esc_attr( $key ); ?>" data-search="<?php echo esc_attr( $search ); ?>" data-tab="<?php echo esc_attr( $field['tab'] ); ?>"<?php echo ! empty( $field['more'] ) ? ' data-more-color hidden' : ''; ?>>
			<?php if ( 'custom' !== $type || 'visual_radio' === ( $field['custom'] ?? '' ) || 'color_presets' === ( $field['custom'] ?? '' ) ) : ?>
				<div class="sv-set__label">
					<span class="sv-set__label-text"><?php echo esc_html( $label ); ?></span>
					<?php if ( '' !== $desc ) : ?><span class="sv-set__desc"><?php echo esc_html( $desc ); ?></span><?php endif; ?>
				</div>
			<?php endif; ?>
			<div class="sv-set__control">
				<?php self::render_control( $key, $field, $value ); ?>
			</div>
		</div>
		<?php
		if ( 'color_danger' === $key ) {
			echo '<div class="sv-set__row sv-set__more-row"><button type="button" class="sv-set__link" id="sv-set-show-more-colors">' . esc_html__( 'Show More', 'skillzversity-lms' ) . '</button></div>';
		}
	}

	public static function render_control( $key, $field, $value ) {
		$type = $field['type'] ?? 'text';
		$name = 'settings[' . $key . ']';
		switch ( $type ) {
			case 'toggle':
				?>
				<label class="sv-set__toggle">
					<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="0">
					<input type="checkbox" name="<?php echo esc_attr( $name ); ?>" value="1" <?php checked( ! empty( $value ) ); ?> data-setting="<?php echo esc_attr( $key ); ?>">
					<span class="sv-set__toggle-ui" aria-hidden="true"></span>
					<span class="screen-reader-text"><?php echo esc_html( $field['label'] ); ?></span>
				</label>
				<?php
				break;
			case 'number':
				?>
				<span class="sv-set__number">
					<input type="number" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>"
						<?php echo isset( $field['min'] ) ? 'min="' . esc_attr( $field['min'] ) . '"' : ''; ?>
						<?php echo isset( $field['max'] ) ? 'max="' . esc_attr( $field['max'] ) . '"' : ''; ?>
						step="<?php echo esc_attr( $field['step'] ?? 1 ); ?>" data-setting="<?php echo esc_attr( $key ); ?>"<?php echo ! empty( $field['linked'] ) ? ' data-linked="' . esc_attr( $field['linked'] ) . '"' : ''; ?>>
					<?php if ( ! empty( $field['suffix'] ) ) : ?><span class="sv-set__suffix"><?php echo esc_html( $field['suffix'] ); ?></span><?php endif; ?>
				</span>
				<?php
				break;
			case 'select':
				?>
				<select name="<?php echo esc_attr( $name ); ?>" data-setting="<?php echo esc_attr( $key ); ?>">
					<?php foreach ( ( $field['choices'] ?? array() ) as $val => $choice_label ) : ?>
						<option value="<?php echo esc_attr( $val ); ?>" <?php selected( (string) $value, (string) $val ); ?>><?php echo esc_html( is_array( $choice_label ) ? $choice_label['label'] : $choice_label ); ?></option>
					<?php endforeach; ?>
				</select>
				<?php
				break;
			case 'page_select':
				self::page_select( $key, (int) $value );
				break;
			case 'radio':
				?>
				<div class="sv-set__radios">
					<?php foreach ( ( $field['choices'] ?? array() ) as $val => $choice ) : ?>
						<label class="sv-set__radio">
							<input type="radio" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $val ); ?>" <?php checked( (string) $value, (string) $val ); ?> data-setting="<?php echo esc_attr( $key ); ?>">
							<span>
								<strong><?php echo esc_html( is_array( $choice ) ? $choice['label'] : $choice ); ?></strong>
								<?php if ( is_array( $choice ) && ! empty( $choice['desc'] ) ) : ?><small><?php echo esc_html( $choice['desc'] ); ?></small><?php endif; ?>
							</span>
						</label>
					<?php endforeach; ?>
				</div>
				<?php
				break;
			case 'checkboxes':
				?>
				<div class="sv-set__checks">
					<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="">
					<?php foreach ( ( $field['choices'] ?? array() ) as $val => $choice_label ) : ?>
						<label class="sv-set__check">
							<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[]" value="<?php echo esc_attr( $val ); ?>" <?php checked( is_array( $value ) && in_array( $val, $value, true ) ); ?> data-setting="<?php echo esc_attr( $key ); ?>">
							<span><?php echo esc_html( $choice_label ); ?></span>
						</label>
					<?php endforeach; ?>
				</div>
				<?php
				break;
			case 'color':
				?>
				<span class="sv-set__color">
					<input type="color" value="<?php echo esc_attr( $value ?: '#000000' ); ?>" data-color-well="<?php echo esc_attr( $key ); ?>" aria-label="<?php echo esc_attr( $field['label'] ); ?>">
					<input type="text" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>" data-setting="<?php echo esc_attr( $key ); ?>" data-color-hex="<?php echo esc_attr( $key ); ?>" maxlength="7" spellcheck="false">
				</span>
				<?php
				break;
			case 'secret':
				$has = '' !== (string) $value;
				?>
				<span class="sv-set__secret">
					<input type="password" name="<?php echo esc_attr( $name ); ?>" value="" autocomplete="new-password" data-setting="<?php echo esc_attr( $key ); ?>" placeholder="<?php echo $has ? esc_attr__( '•••••••• (saved — leave blank to keep)', 'skillzversity-lms' ) : esc_attr__( 'Paste secret', 'skillzversity-lms' ); ?>">
					<?php if ( $has ) : ?><span class="sv-set__saved-badge"><?php esc_html_e( 'Saved', 'skillzversity-lms' ); ?></span><?php endif; ?>
				</span>
				<?php
				break;
			case 'textarea':
			case 'html':
				?>
				<textarea name="<?php echo esc_attr( $name ); ?>" rows="4" data-setting="<?php echo esc_attr( $key ); ?>"><?php echo esc_textarea( (string) $value ); ?></textarea>
				<?php
				break;
			case 'media':
				self::media_field( $key, (int) $value );
				break;
			case 'slug':
				?>
				<span class="sv-set__slug">
					<?php if ( ! empty( $field['prefix_url'] ) ) : ?><span class="sv-set__slug-prefix"><?php echo esc_html( trailingslashit( home_url() ) ); ?></span><?php endif; ?>
					<input type="text" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>" data-setting="<?php echo esc_attr( $key ); ?>" spellcheck="false">
				</span>
				<?php
				break;
			case 'email':
				?>
				<input type="email" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>" data-setting="<?php echo esc_attr( $key ); ?>">
				<?php
				break;
			case 'custom':
				self::render_custom( $key, $field, $value );
				break;
			default:
				?>
				<input type="text" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" data-setting="<?php echo esc_attr( $key ); ?>">
				<?php
		}
	}

	public static function page_select( $key, $value ) {
		static $pages = null;
		if ( null === $pages ) {
			$pages = get_pages( array( 'sort_column' => 'post_title', 'post_status' => array( 'publish', 'draft' ) ) );
		}
		?>
		<select name="settings[<?php echo esc_attr( $key ); ?>]" data-setting="<?php echo esc_attr( $key ); ?>">
			<option value="0"><?php esc_html_e( '— Select page —', 'skillzversity-lms' ); ?></option>
			<?php foreach ( $pages as $page ) : ?>
				<option value="<?php echo esc_attr( $page->ID ); ?>" <?php selected( $value, $page->ID ); ?>><?php echo esc_html( $page->post_title ); ?> (<?php echo esc_html( $page->post_name ); ?>)</option>
			<?php endforeach; ?>
		</select>
		<?php
	}

	public static function media_field( $key, $value ) {
		$url = $value ? wp_get_attachment_image_url( $value, 'medium' ) : '';
		?>
		<span class="sv-set__media">
			<span class="sv-set__media-preview" data-media-preview="<?php echo esc_attr( $key ); ?>">
				<?php if ( $url ) : ?><img src="<?php echo esc_url( $url ); ?>" alt=""><?php else : ?><span class="sv-set__media-empty"><?php esc_html_e( 'No image', 'skillzversity-lms' ); ?></span><?php endif; ?>
			</span>
			<input type="hidden" name="settings[<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( $value ); ?>" data-setting="<?php echo esc_attr( $key ); ?>">
			<button type="button" class="button" data-media-pick="<?php echo esc_attr( $key ); ?>"><?php esc_html_e( 'Upload / Choose', 'skillzversity-lms' ); ?></button>
			<button type="button" class="button-link" data-media-clear="<?php echo esc_attr( $key ); ?>" <?php echo $value ? '' : 'hidden'; ?>><?php esc_html_e( 'Remove', 'skillzversity-lms' ); ?></button>
		</span>
		<?php
	}

	// ---------------------------------------------------------------------
	// Custom renderers
	// ---------------------------------------------------------------------

	public static function render_custom( $key, $field, $value ) {
		$custom = $field['custom'] ?? '';
		switch ( $custom ) {
			case 'visual_radio':
				self::visual_radio( $key, $field, (string) $value );
				break;
			case 'color_presets':
				self::color_presets( $key, (string) $value );
				break;
			case 'page_features':
				self::page_features( $key, is_array( $value ) ? $value : SV_Settings::default_page_features() );
				break;
			case 'builder_matrix':
				self::builder_matrix( $key, is_array( $value ) ? $value : SV_Settings::default_builder_matrix() );
				break;
			case 'grade_scale':
				self::grade_scale( $key, is_array( $value ) ? $value : SV_Settings::default_grade_scale() );
				break;
			case 'notif_matrix':
				self::notif_matrix( $key, is_array( $value ) ? $value : SV_Settings::default_notif_matrix() );
				break;
			case 'plans':
			case 'gateways':
			case 'taxrates':
				if ( class_exists( 'SV_Settings_Commerce' ) ) {
					SV_Settings_Commerce::render_custom( $custom, $key, $field, $value );
				} else {
					echo '<p>' . esc_html__( 'Commerce module loading…', 'skillzversity-lms' ) . '</p>';
				}
				break;
			case 'cert_gallery':
				if ( class_exists( 'SV_Settings_Cert' ) ) {
					SV_Settings_Cert::render_gallery( $key, $field, $value );
				}
				break;
			case 'email_compose':
				if ( class_exists( 'SV_Settings_Email' ) ) {
					SV_Settings_Email::render_compose( $key, $field, $value );
				}
				break;
			case 'license_card':
				self::license_card();
				break;
			default:
				do_action( 'sv_settings_render_custom', $custom, $key, $field, $value );
		}
	}

	private static function visual_radio( $key, $field, $value ) {
		?>
		<div class="sv-set__visual-radios" data-visual-radio="<?php echo esc_attr( $key ); ?>">
			<?php foreach ( ( $field['choices'] ?? array() ) as $val => $choice_label ) : ?>
				<label class="sv-set__visual<?php echo $value === $val ? ' is-active' : ''; ?>">
					<input type="radio" name="settings[<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( $val ); ?>" <?php checked( $value, $val ); ?> data-setting="<?php echo esc_attr( $key ); ?>">
					<span class="sv-set__visual-thumb sv-set__visual-thumb--<?php echo esc_attr( $key . '-' . $val ); ?>" aria-hidden="true">
						<i class="sv-vt-head"></i><i class="sv-vt-main"></i><i class="sv-vt-side"></i><i class="sv-vt-line"></i><i class="sv-vt-line short"></i>
					</span>
					<span class="sv-set__visual-label"><?php echo esc_html( $choice_label ); ?></span>
				</label>
			<?php endforeach; ?>
		</div>
		<?php
	}

	public static function color_presets_data() {
		return array(
			'skillzversity' => array( 'label' => 'Skillzversity', 'colors' => array( 'color_primary' => '#0B3DFF', 'color_primary_hover' => '#0829B8', 'color_primary_light' => '#E8EDFF', 'color_secondary' => '#FF7A00', 'color_dark' => '#0A1F44', 'color_text' => '#101828', 'color_muted' => '#57606E', 'color_background' => '#FBFAF6', 'color_border' => '#E8E3D8', 'color_success' => '#0B7A55', 'color_warning' => '#C27100', 'color_danger' => '#D92D20' ) ),
			'ocean' => array( 'label' => 'Ocean', 'colors' => array( 'color_primary' => '#0369A1', 'color_primary_hover' => '#075985', 'color_primary_light' => '#E0F2FE', 'color_secondary' => '#06B6D4', 'color_dark' => '#082F49', 'color_text' => '#0F172A', 'color_muted' => '#64748B', 'color_background' => '#F8FAFC', 'color_border' => '#E2E8F0', 'color_success' => '#059669', 'color_warning' => '#D97706', 'color_danger' => '#DC2626' ) ),
			'forest' => array( 'label' => 'Forest', 'colors' => array( 'color_primary' => '#166534', 'color_primary_hover' => '#14532D', 'color_primary_light' => '#DCFCE7', 'color_secondary' => '#CA8A04', 'color_dark' => '#052E16', 'color_text' => '#1A2E1D', 'color_muted' => '#5B6B5D', 'color_background' => '#F7FAF5', 'color_border' => '#DFE8DC', 'color_success' => '#16A34A', 'color_warning' => '#D97706', 'color_danger' => '#DC2626' ) ),
			'sunset' => array( 'label' => 'Sunset', 'colors' => array( 'color_primary' => '#C2410C', 'color_primary_hover' => '#9A3412', 'color_primary_light' => '#FFEDD5', 'color_secondary' => '#DB2777', 'color_dark' => '#431407', 'color_text' => '#2A1A12', 'color_muted' => '#7A5C4F', 'color_background' => '#FFF9F3', 'color_border' => '#F3E2D3', 'color_success' => '#0B7A55', 'color_warning' => '#D97706', 'color_danger' => '#DC2626' ) ),
			'mono' => array( 'label' => 'Mono', 'colors' => array( 'color_primary' => '#111827', 'color_primary_hover' => '#000000', 'color_primary_light' => '#F3F4F6', 'color_secondary' => '#6B7280', 'color_dark' => '#030712', 'color_text' => '#111827', 'color_muted' => '#6B7280', 'color_background' => '#FFFFFF', 'color_border' => '#E5E7EB', 'color_success' => '#059669', 'color_warning' => '#D97706', 'color_danger' => '#DC2626' ) ),
		);
	}

	private static function color_presets( $key, $value ) {
		$presets = self::color_presets_data();
		?>
		<div class="sv-set__presets" data-presets>
			<?php foreach ( $presets as $slug => $preset ) : ?>
				<label class="sv-set__preset<?php echo $value === $slug ? ' is-active' : ''; ?>">
					<input type="radio" name="settings[<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( $slug ); ?>" <?php checked( $value, $slug ); ?> data-setting="<?php echo esc_attr( $key ); ?>" data-preset-colors="<?php echo esc_attr( wp_json_encode( $preset['colors'] ) ); ?>">
					<span class="sv-set__preset-swatches" aria-hidden="true">
						<?php foreach ( array( 'color_primary', 'color_secondary', 'color_dark', 'color_background' ) as $ck ) : ?>
							<i style="background:<?php echo esc_attr( $preset['colors'][ $ck ] ); ?>"></i>
						<?php endforeach; ?>
					</span>
					<span><?php echo esc_html( $preset['label'] ); ?></span>
				</label>
			<?php endforeach; ?>
		</div>
		<?php
	}

	private static function page_features( $key, $value ) {
		$labels = SV_Settings::page_feature_labels();
		// Ensure every known feature appears exactly once.
		$seen = array();
		$rows = array();
		foreach ( $value as $row ) {
			$k = $row['key'] ?? '';
			if ( isset( $labels[ $k ] ) && ! isset( $seen[ $k ] ) ) {
				$rows[] = array( 'key' => $k, 'visible' => ! empty( $row['visible'] ) ? 1 : 0 );
				$seen[ $k ] = 1;
			}
		}
		foreach ( array_keys( $labels ) as $k ) {
			if ( ! isset( $seen[ $k ] ) ) {
				$rows[] = array( 'key' => $k, 'visible' => 1 );
			}
		}
		?>
		<div class="sv-set__features" data-features="<?php echo esc_attr( $key ); ?>">
			<?php foreach ( $rows as $i => $row ) : ?>
				<div class="sv-set__feature" draggable="true" data-feature="<?php echo esc_attr( $row['key'] ); ?>">
					<span class="sv-set__grip" aria-hidden="true">⠿</span>
					<span class="sv-set__feature-label"><?php echo esc_html( $labels[ $row['key'] ] ); ?></span>
					<span class="sv-set__feature-actions">
						<button type="button" class="sv-set__mini" data-feature-up aria-label="<?php esc_attr_e( 'Move up', 'skillzversity-lms' ); ?>">↑</button>
						<button type="button" class="sv-set__mini" data-feature-down aria-label="<?php esc_attr_e( 'Move down', 'skillzversity-lms' ); ?>">↓</button>
						<button type="button" class="sv-set__mini sv-set__eye<?php echo $row['visible'] ? '' : ' is-off'; ?>" data-feature-eye aria-pressed="<?php echo $row['visible'] ? 'true' : 'false'; ?>" aria-label="<?php esc_attr_e( 'Toggle visibility', 'skillzversity-lms' ); ?>">
							<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
						</button>
					</span>
					<input type="hidden" name="settings[<?php echo esc_attr( $key ); ?>][<?php echo esc_attr( $i ); ?>][key]" value="<?php echo esc_attr( $row['key'] ); ?>" data-feature-key>
					<input type="hidden" name="settings[<?php echo esc_attr( $key ); ?>][<?php echo esc_attr( $i ); ?>][visible]" value="<?php echo esc_attr( $row['visible'] ); ?>" data-feature-visible>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
	}

	private static function builder_matrix( $key, $value ) {
		?>
		<input type="hidden" name="settings[<?php echo esc_attr( $key ); ?>][_present]" value="1">
		<table class="sv-set__matrix">
			<thead>
				<tr><th><?php esc_html_e( 'Field', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Admin', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Instructor', 'skillzversity-lms' ); ?></th></tr>
			</thead>
			<tbody>
				<?php foreach ( SV_Settings::builder_fields() as $group ) : ?>
					<tr class="sv-set__matrix-group"><th colspan="3"><?php echo esc_html( $group['label'] ); ?></th></tr>
					<?php foreach ( $group['fields'] as $fkey => $flabel ) : ?>
						<?php $row = $value[ $fkey ] ?? array( 'admin' => 1, 'instructor' => 1 ); ?>
						<tr>
							<td><?php echo esc_html( $flabel ); ?></td>
							<td><input type="checkbox" name="settings[<?php echo esc_attr( $key ); ?>][<?php echo esc_attr( $fkey ); ?>][admin]" value="1" <?php checked( ! empty( $row['admin'] ) ); ?> data-setting="<?php echo esc_attr( $key ); ?>"></td>
							<td><input type="checkbox" name="settings[<?php echo esc_attr( $key ); ?>][<?php echo esc_attr( $fkey ); ?>][instructor]" value="1" <?php checked( ! empty( $row['instructor'] ) ); ?> data-setting="<?php echo esc_attr( $key ); ?>"></td>
						</tr>
					<?php endforeach; ?>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	private static function grade_scale( $key, $value ) {
		?>
		<div class="sv-set__scale" data-grade-scale="<?php echo esc_attr( $key ); ?>">
			<table class="sv-set__matrix">
				<thead><tr><th><?php esc_html_e( 'Grade', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Min %', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Max %', 'skillzversity-lms' ); ?></th><th></th></tr></thead>
				<tbody data-scale-rows>
					<?php foreach ( $value as $i => $row ) : ?>
						<tr data-scale-row>
							<td><input type="text" name="settings[<?php echo esc_attr( $key ); ?>][<?php echo esc_attr( $i ); ?>][grade]" value="<?php echo esc_attr( $row['grade'] ?? '' ); ?>" maxlength="3" data-setting="<?php echo esc_attr( $key ); ?>"></td>
							<td><input type="number" name="settings[<?php echo esc_attr( $key ); ?>][<?php echo esc_attr( $i ); ?>][min]" value="<?php echo esc_attr( $row['min'] ?? 0 ); ?>" min="0" max="100" data-setting="<?php echo esc_attr( $key ); ?>"></td>
							<td><input type="number" name="settings[<?php echo esc_attr( $key ); ?>][<?php echo esc_attr( $i ); ?>][max]" value="<?php echo esc_attr( $row['max'] ?? 100 ); ?>" min="0" max="100" data-setting="<?php echo esc_attr( $key ); ?>"></td>
							<td><button type="button" class="sv-set__mini sv-set__danger" data-scale-remove aria-label="<?php esc_attr_e( 'Remove row', 'skillzversity-lms' ); ?>">×</button></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<button type="button" class="button" data-scale-add><?php esc_html_e( 'Add Grade', 'skillzversity-lms' ); ?></button>
		</div>
		<?php
	}

	private static function notif_matrix( $key, $value ) {
		?>
		<input type="hidden" name="settings[<?php echo esc_attr( $key ); ?>][_present]" value="1">
		<table class="sv-set__matrix">
			<thead><tr><th><?php esc_html_e( 'Event', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'On Site', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Push', 'skillzversity-lms' ); ?></th></tr></thead>
			<tbody>
				<?php foreach ( SV_Settings::notif_events() as $group ) : ?>
					<tr class="sv-set__matrix-group"><th colspan="3"><?php echo esc_html( $group['label'] ); ?></th></tr>
					<?php foreach ( $group['events'] as $ekey => $elabel ) : ?>
						<?php $row = $value[ $ekey ] ?? array( 'onsite' => 1, 'push' => 0 ); ?>
						<tr>
							<td><?php echo esc_html( $elabel ); ?></td>
							<td><input type="checkbox" name="settings[<?php echo esc_attr( $key ); ?>][<?php echo esc_attr( $ekey ); ?>][onsite]" value="1" <?php checked( ! empty( $row['onsite'] ) ); ?> data-setting="<?php echo esc_attr( $key ); ?>"></td>
							<td><input type="checkbox" disabled title="<?php esc_attr_e( 'Push notifications are coming soon', 'skillzversity-lms' ); ?>"> <span class="sv-set__soon"><?php esc_html_e( 'Coming soon', 'skillzversity-lms' ); ?></span></td>
						</tr>
					<?php endforeach; ?>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	private static function license_card() {
		$counts = array(
			'courses' => (int) wp_count_posts( 'sv_course' )->publish,
		);
		?>
		<div class="sv-set__license">
			<div class="sv-set__license-badge" aria-hidden="true">
				<svg viewBox="0 0 24 24" width="28" height="28" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 6 9 17l-5-5"/></svg>
			</div>
			<h3><?php esc_html_e( 'Skillzversity LMS — built for you, no licence needed', 'skillzversity-lms' ); ?></h3>
			<p class="sv-set__license-status"><span class="sv-set__dot"></span><?php esc_html_e( 'Active — full feature set unlocked', 'skillzversity-lms' ); ?></p>
			<dl class="sv-set__license-meta">
				<div><dt><?php esc_html_e( 'Version', 'skillzversity-lms' ); ?></dt><dd><?php echo esc_html( SV_LMS_VERSION ); ?></dd></div>
				<div><dt><?php esc_html_e( 'Settings schema', 'skillzversity-lms' ); ?></dt><dd>v<?php echo esc_html( SV_Settings::VERSION ); ?></dd></div>
				<div><dt><?php esc_html_e( 'Published courses', 'skillzversity-lms' ); ?></dt><dd><?php echo esc_html( number_format_i18n( $counts['courses'] ) ); ?></dd></div>
				<div><dt><?php esc_html_e( 'Licence key', 'skillzversity-lms' ); ?></dt><dd><?php esc_html_e( 'Not required — this LMS is your own custom build', 'skillzversity-lms' ); ?></dd></div>
			</dl>
			<p class="sv-set__desc"><?php esc_html_e( 'No subscriptions, no renewals, no feature gates. Updates ship with your Skillzversity build.', 'skillzversity-lms' ); ?></p>
		</div>
		<?php
	}

	public static function icon( $name ) {
		$paths = array(
			'sliders' => '<path d="M4 6h10M18 6h2M4 12h4M12 12h8M4 18h13M21 18h-1"/><circle cx="16" cy="6" r="2"/><circle cx="10" cy="12" r="2"/><circle cx="19" cy="18" r="2"/>',
			'book'    => '<path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2Z"/>',
			'card'    => '<rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20"/>',
			'palette' => '<circle cx="12" cy="12" r="9"/><circle cx="8" cy="10" r="1.2" fill="currentColor"/><circle cx="12" cy="7.5" r="1.2" fill="currentColor"/><circle cx="16" cy="10" r="1.2" fill="currentColor"/><path d="M12 21c4 0 5-1.5 5-3s-1-2-2.5-2H12a3 3 0 0 1-3-3"/>',
			'wrench'  => '<path d="M14.7 6.3a4.5 4.5 0 0 0-6 6L3 18l3 3 5.7-5.7a4.5 4.5 0 0 0 6-6L14 13l-3-3 3.7-3.7Z"/>',
			'grid'    => '<rect x="3" y="3" width="18" height="18" rx="2"/><path d="M3 9h18M3 15h18M9 3v18M15 3v18"/>',
			'mail'    => '<rect x="2" y="4" width="20" height="16" rx="2"/><path d="m22 7-10 6L2 7"/>',
			'bell'    => '<path d="M18 8a6 6 0 1 0-12 0c0 7-3 8-3 8h18s-3-1-3-8"/><path d="M10.3 21a2 2 0 0 0 3.4 0"/>',
			'lock'    => '<rect x="3" y="11" width="18" height="10" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>',
			'award'   => '<circle cx="12" cy="8" r="6"/><path d="M8.5 13.5 7 22l5-3 5 3-1.5-8.5"/>',
			'key'     => '<circle cx="8" cy="15" r="5"/><path d="m11.5 11.5 9-9M17 5l3 3M14 8l2 2"/>',
		);
		$path = $paths[ $name ] ?? $paths['sliders'];
		return '<svg class="sv-set__nav-icon" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $path . '</svg>';
	}
}
