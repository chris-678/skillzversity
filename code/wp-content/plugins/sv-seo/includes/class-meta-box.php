<?php
/** Per-post SEO meta box (title, description, keyphrase, noindex, OG image). @package Skillzversity\Seo */
namespace Skillzversity\Seo;
defined( 'ABSPATH' ) || exit;

final class Meta_Box {
	private const NONCE = 'sv_seo_meta_nonce';

	public static function init(): void {
		add_action( 'add_meta_boxes', array( self::class, 'add' ) );
		add_action( 'save_post', array( self::class, 'save' ), 10, 2 );
	}

	public static function add(): void {
		foreach ( meta_box_post_types() as $type ) {
			add_meta_box( 'sv_seo', __( 'SEO (Skillzversity)', 'sv-seo' ), array( self::class, 'render' ), $type, 'normal', 'default' );
		}
	}

	public static function render( \WP_Post $post ): void {
		wp_nonce_field( self::NONCE, self::NONCE );
		$title   = (string) get_post_meta( $post->ID, META_TITLE, true );
		$desc    = (string) get_post_meta( $post->ID, META_DESC, true );
		$key     = (string) get_post_meta( $post->ID, META_KEY, true );
		$og      = (string) get_post_meta( $post->ID, META_OG, true );
		$noindex = (bool) get_post_meta( $post->ID, META_NOINDEX, true );
		?>
		<p><label for="sv_seo_title"><strong><?php esc_html_e( 'SEO title override', 'sv-seo' ); ?></strong></label><br />
			<input type="text" id="sv_seo_title" name="sv_seo_title" class="widefat" value="<?php echo esc_attr( $title ); ?>" placeholder="<?php esc_attr_e( 'Leave empty to use the post title + template', 'sv-seo' ); ?>" /></p>
		<p><label for="sv_seo_description"><strong><?php esc_html_e( 'Meta description', 'sv-seo' ); ?></strong></label><br />
			<textarea id="sv_seo_description" name="sv_seo_description" class="widefat" rows="3" placeholder="<?php esc_attr_e( 'Leave empty to use the excerpt / content (155 characters)', 'sv-seo' ); ?>"><?php echo esc_textarea( $desc ); ?></textarea>
			<span class="description"><?php esc_html_e( 'Aim for 150-160 characters.', 'sv-seo' ); ?></span></p>
		<p><label for="sv_seo_keyphrase"><strong><?php esc_html_e( 'Focus keyphrase (optional, for your reference)', 'sv-seo' ); ?></strong></label><br />
			<input type="text" id="sv_seo_keyphrase" name="sv_seo_keyphrase" class="widefat" value="<?php echo esc_attr( $key ); ?>" /></p>
		<p><label for="sv_seo_og_image"><strong><?php esc_html_e( 'Social image URL override (optional)', 'sv-seo' ); ?></strong></label><br />
			<input type="url" id="sv_seo_og_image" name="sv_seo_og_image" class="widefat" value="<?php echo esc_url( $og ); ?>" /></p>
		<p><label for="sv_seo_noindex"><input type="checkbox" id="sv_seo_noindex" name="sv_seo_noindex" value="1" <?php checked( $noindex ); ?> />
			<?php esc_html_e( 'Noindex this item (hide from search engines)', 'sv-seo' ); ?></label></p>
		<?php
	}

	/** Save handler: nonce, autosave/revision and capability checks before writing. */
	public static function save( int $post_id, \WP_Post $post ): void {
		if ( ! isset( $_POST[ self::NONCE ] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE ] ) ), self::NONCE ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		if ( ! in_array( $post->post_type, meta_box_post_types(), true ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$text = static fn( string $k ): string => isset( $_POST[ $k ] ) ? sanitize_text_field( wp_unslash( $_POST[ $k ] ) ) : '';
		self::update_or_delete( $post_id, META_TITLE, $text( 'sv_seo_title' ) );
		self::update_or_delete( $post_id, META_KEY, $text( 'sv_seo_keyphrase' ) );
		self::update_or_delete( $post_id, META_DESC, isset( $_POST['sv_seo_description'] ) ? sanitize_textarea_field( wp_unslash( $_POST['sv_seo_description'] ) ) : '' );
		self::update_or_delete( $post_id, META_OG, isset( $_POST['sv_seo_og_image'] ) ? esc_url_raw( wp_unslash( $_POST['sv_seo_og_image'] ) ) : '' );
		self::update_or_delete( $post_id, META_NOINDEX, empty( $_POST['sv_seo_noindex'] ) ? '' : '1' );
	}

	private static function update_or_delete( int $post_id, string $key, string $value ): void {
		if ( '' === $value ) {
			delete_post_meta( $post_id, $key );
		} else {
			update_post_meta( $post_id, $key, $value );
		}
	}
}
