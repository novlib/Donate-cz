<?php
/**
 * Campaigns stored as dcz_campaign posts.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Campaigns;

use DonateCZ\Domain\Campaign;

defined( 'ABSPATH' ) || exit;

/**
 * Settings live in one post meta value as JSON (never PHP-serialized data
 * built from input), always sanitized by Campaign::sanitize().
 */
final class CampaignRepository implements CampaignSource {

	/**
	 * Loads a campaign.
	 *
	 * @param int $id Post ID.
	 */
	public function find( int $id ): ?Campaign {
		if ( $id <= 0 ) {
			return null;
		}
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post || Campaign::POST_TYPE !== $post->post_type || 'trash' === $post->post_status ) {
			return null;
		}
		$campaign              = new Campaign( self::decode( get_post_meta( $id, Campaign::META_KEY, true ) ) );
		$campaign->id          = $id;
		$campaign->title       = (string) $post->post_title;
		$campaign->description = (string) $post->post_content;
		$campaign->published   = 'publish' === $post->post_status;
		$campaign->excerpt     = (string) $post->post_excerpt;
		$campaign->image_id    = (int) get_post_thumbnail_id( $post );
		return $campaign;
	}

	/**
	 * Published campaigns, newest first.
	 *
	 * @param int $limit At most this many (1-100).
	 * @return list<Campaign>
	 */
	public function published( int $limit ): array {
		$ids = get_posts(
			array(
				'post_type'        => Campaign::POST_TYPE,
				'post_status'      => 'publish',
				'numberposts'      => max( 1, min( 100, $limit ) ),
				'orderby'          => 'date',
				'order'            => 'DESC',
				'fields'           => 'ids',
				'suppress_filters' => true,
			)
		);
		$out = array();
		foreach ( $ids as $id ) {
			$campaign = $this->find( (int) $id );
			if ( null !== $campaign ) {
				$out[] = $campaign;
			}
		}
		return $out;
	}

	/**
	 * Stores sanitized settings.
	 *
	 * @param int   $id    Post ID.
	 * @param mixed $input Submitted settings.
	 * @return array<string, mixed> Stored settings.
	 */
	public function save_settings( int $id, mixed $input ): array {
		$settings = Campaign::sanitize( $input );
		update_post_meta( $id, Campaign::META_KEY, wp_slash( (string) wp_json_encode( $settings ) ) );
		return $settings;
	}

	/**
	 * Raw stored settings of a campaign (for duplication).
	 *
	 * @param int $id Post ID.
	 * @return array<string, mixed>
	 */
	public function settings( int $id ): array {
		return self::decode( get_post_meta( $id, Campaign::META_KEY, true ) );
	}

	/**
	 * Decodes and re-sanitizes stored settings.
	 *
	 * @param mixed $raw Meta value.
	 * @return array<string, mixed>
	 */
	public static function decode( mixed $raw ): array {
		$data = is_string( $raw ) && '' !== $raw ? json_decode( $raw, true, 8 ) : null;
		return Campaign::sanitize( is_array( $data ) ? $data : array() );
	}
}
