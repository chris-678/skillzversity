<?php
/**
 * Comments: list + form, used on posts, pages and course reviews.
 *
 * @package Skillzversity_Theme
 */

if ( post_password_required() ) {
	return;
}
?>

<section id="comments" class="comments-area">
	<?php if ( have_comments() ) : ?>
		<h3 style="font-size:var(--step-1)">
			<?php
			printf(
				/* translators: %s: comment count. */
				esc_html( _n( '%s comment', '%s comments', (int) get_comments_number(), 'skillzversity-theme' ) ),
				esc_html( number_format_i18n( (int) get_comments_number() ) )
			);
			?>
		</h3>
		<ol class="comment-list">
			<?php
			wp_list_comments(
				array(
					'style'       => 'ol',
					'avatar_size' => 48,
					'short_ping'  => true,
				)
			);
			?>
		</ol>
		<?php
		the_comments_pagination(
			array(
				'prev_text' => __( '← Older', 'skillzversity-theme' ),
				'next_text' => __( 'Newer →', 'skillzversity-theme' ),
			)
		);
		?>
	<?php endif; ?>

	<?php if ( ! comments_open() && get_comments_number() ) : ?>
		<p class="sv-alert"><?php esc_html_e( 'Comments are closed for this page.', 'skillzversity-theme' ); ?></p>
	<?php endif; ?>

	<?php
	comment_form(
		array(
			'title_reply'         => __( 'Join the conversation', 'skillzversity-theme' ),
			'title_reply_to'      => __( 'Reply to %s', 'skillzversity-theme' ),
			'label_submit'        => __( 'Post comment', 'skillzversity-theme' ),
			'comment_notes_before' => '<p style="color:var(--muted);font-size:var(--step--2)">' . esc_html__( 'Be kind and constructive. Your email address will not be published.', 'skillzversity-theme' ) . '</p>',
			'class_form'          => 'comment-form',
			'class_submit'        => 'submit',
		)
	);
	?>
</section>
