<?php
/**
 * Keeps the stored form of a campaign in step with its content.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Forms;

use DonateCZ\Domain\Campaign;

defined( 'ABSPATH' ) || exit;

/**
 * The block editor saves the form as blocks in the campaign content. On
 * every save (editor, REST, revision restore) the blocks are parsed and
 * sanitized once and stored as JSON in post meta, which the renderer and
 * the validator read. A content without a form block removes the stored
 * form: the campaign then uses the default form.
 */
final class FormSync {

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'save_post_' . Campaign::POST_TYPE, array( self::class, 'on_save' ), 20, 2 );
	}

	/**
	 * Save hook.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post.
	 */
	public static function on_save( int $post_id, \WP_Post $post ): void {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		self::store( $post_id, (string) $post->post_content );
	}

	/**
	 * Deletes the autosaves of a campaign (all users).
	 *
	 * @param int $post_id Campaign.
	 * @return int Deleted autosaves.
	 */
	public static function delete_autosaves( int $post_id ): int {
		$count    = 0;
		$children = get_children(
			array(
				'post_parent' => $post_id,
				'post_type'   => 'revision',
				'post_status' => 'inherit',
				'numberposts' => -1,
			)
		);
		foreach ( $children as $child ) {
			// Autosaves are revisions named "<parent>-autosave-v1".
			if ( $child instanceof \WP_Post && str_contains( $child->post_name, '-autosave-' ) ) {
				wp_delete_post_revision( $child->ID );
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Stores the form found in a content (or removes the stored one).
	 *
	 * @param int    $post_id Campaign.
	 * @param string $content Post content.
	 */
	public static function store( int $post_id, string $content ): ?FormSchema {
		$form = FormSchema::from_blocks( parse_blocks( $content ) );
		if ( null === $form ) {
			delete_post_meta( $post_id, Campaign::FORM_META );
			return null;
		}
		update_post_meta( $post_id, Campaign::FORM_META, wp_slash( (string) wp_json_encode( $form->to_array(), JSON_UNESCAPED_UNICODE ) ) );
		return $form;
	}

	/**
	 * Converts a campaign of Donate CZ 1.0.7 (migration 13): the content was
	 * the description, it moves to its own field, and the content becomes
	 * the form the campaign showed until now. A campaign that already has a
	 * form is left as it is.
	 *
	 * @param int      $post_id Campaign.
	 * @param \Closure $write   Writes the new post content: fn( int $id, string $content ): void.
	 * @return bool Whether the campaign was converted.
	 */
	public static function convert( int $post_id, \Closure $write ): bool {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || Campaign::POST_TYPE !== $post->post_type ) {
			return false;
		}
		$content = (string) $post->post_content;
		if ( str_contains( $content, '<!-- wp:' . FormFields::NAMESPACE_PREFIX . FormFields::WRAPPER ) ) {
			self::store( $post_id, $content );
			return false;
		}
		if ( '' === (string) get_post_meta( $post_id, Campaign::DESCRIPTION_META, true ) && '' !== trim( $content ) ) {
			update_post_meta( $post_id, Campaign::DESCRIPTION_META, wp_slash( $content ) );
		}
		$settings = json_decode( (string) get_post_meta( $post_id, Campaign::META_KEY, true ), true );
		$form     = FormDefaults::for_campaign( new Campaign( Campaign::sanitize( is_array( $settings ) ? $settings : array() ) ) );
		$markup   = FormDefaults::markup( $form );
		$write( $post_id, $markup );
		self::store( $post_id, $markup );
		return true;
	}
}
