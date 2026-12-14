<?php
/**
 * Campaigns stored as dcz_campaign posts.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Campaigns;

use DonateCZ\Domain\Campaign;
use DonateCZ\Forms\FormSchema;
use DonateCZ\I18n\Multilingual;

defined( 'ABSPATH' ) || exit;

/**
 * Settings live in one post meta value as JSON (never PHP-serialized data
 * built from input), always sanitized by Campaign::sanitize().
 */
final class CampaignRepository implements CampaignSource {

	/**
	 * Constructor.
	 *
	 * @param Multilingual|null $ml Campaign translations (Polylang, WPML).
	 */
	public function __construct( private ?Multilingual $ml = null ) {
	}

	/**
	 * ID of the original campaign (default language) of a translation.
	 *
	 * @param int $id Post ID.
	 */
	public function original_id( int $id ): int {
		return null === $this->ml ? $id : $this->ml->original( $id, Campaign::POST_TYPE );
	}

	/**
	 * Loads a campaign. On a multilingual site any translation resolves to
	 * the original campaign: its ID, settings and status; title,
	 * description, excerpt and image come from the translation in the
	 * current language.
	 *
	 * @param int $id Post ID (original or translation).
	 */
	public function find( int $id ): ?Campaign {
		if ( $id <= 0 ) {
			return null;
		}
		$id   = $this->original_id( $id );
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post || Campaign::POST_TYPE !== $post->post_type || 'trash' === $post->post_status ) {
			return null;
		}
		$campaign            = new Campaign( self::decode( get_post_meta( $id, Campaign::META_KEY, true ) ) );
		$campaign->id        = $id;
		$campaign->published = 'publish' === $post->post_status;
		$campaign->form_id   = $this->form_id( $id );
		$shown               = null === $this->ml ? $id : $this->ml->post( $id, Campaign::POST_TYPE );
		if ( $shown !== $id ) {
			$translation = get_post( $shown );
			$post        = $translation instanceof \WP_Post && 'publish' === $translation->post_status ? $translation : $post;
		}
		$campaign->form        = FormSchema::from_array( json_decode( (string) get_post_meta( $id, Campaign::FORM_META, true ), true ) );
		$description           = (string) get_post_meta( $post->ID, Campaign::DESCRIPTION_META, true );
		$campaign->title       = (string) $post->post_title;
		$campaign->description = '' === $description && $post->ID !== $id ? (string) get_post_meta( $id, Campaign::DESCRIPTION_META, true ) : $description;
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
				'post_type'   => Campaign::POST_TYPE,
				'post_status' => 'publish',
				'numberposts' => max( 1, min( 100, $limit ) ),
				'orderby'     => 'date',
				'order'       => 'DESC',
				'fields'      => 'ids',
			)
		);
		$out = array();
		foreach ( $ids as $id ) {
			if ( $this->original_id( (int) $id ) !== (int) $id ) {
				continue; // A translation: listed through its original.
			}
			$campaign = $this->find( (int) $id );
			if ( null !== $campaign ) {
				$out[] = $campaign;
			}
		}
		return $out;
	}

	/**
	 * Campaign titles for admin drop-downs (any status but trash), by title.
	 *
	 * @param int $limit At most this many (1-500).
	 * @return array<int, string> Post ID => title.
	 */
	public function choices( int $limit = 200 ): array {
		$out = array();
		foreach ( get_posts(
			array(
				'post_type'      => Campaign::POST_TYPE,
				'post_status'    => array( 'publish', 'future', 'draft', 'pending', 'private' ),
				'posts_per_page' => max( 1, min( 500, $limit ) ),
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		) as $post ) {
			$out[ (int) $post->ID ] = get_the_title( $post );
		}
		return $out;
	}

	/**
	 * Stored form ID of a campaign ('' when it has none yet).
	 *
	 * @param int $id Post ID.
	 */
	public function form_id( int $id ): string {
		$value = get_post_meta( $this->original_id( $id ), Campaign::FORM_ID_META, true );
		return Campaign::valid_form_id( $value ) ? (string) $value : '';
	}

	/**
	 * Gives a campaign its form ID when it has none: six random characters,
	 * unique among campaigns. A translation uses the original's ID.
	 *
	 * @param int $id Post ID.
	 * @return string The form ID ('' for a translation or a non-campaign).
	 */
	public function ensure_form_id( int $id ): string {
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post instanceof \WP_Post || Campaign::POST_TYPE !== $post->post_type || $this->original_id( $id ) !== $id ) {
			return $this->form_id( $id );
		}
		$current = $this->form_id( $id );
		if ( '' !== $current ) {
			return $current;
		}
		do {
			$candidate = self::random_form_id();
		} while ( null !== $this->post_id_by_form_id( $candidate ) );
		update_post_meta( $id, Campaign::FORM_ID_META, $candidate );
		return $candidate;
	}

	/**
	 * Campaign by its form ID ([donate_cz_form id="…"]), or null.
	 *
	 * @param string $form_id Form ID.
	 */
	public function find_by_form_id( string $form_id ): ?Campaign {
		$id = Campaign::valid_form_id( $form_id ) ? $this->post_id_by_form_id( $form_id ) : null;
		return null === $id ? null : $this->find( $id );
	}

	/**
	 * Post ID holding a form ID (any status, so a restored campaign keeps a unique ID; find() skips the trash).
	 *
	 * @param string $form_id Form ID.
	 */
	private function post_id_by_form_id( string $form_id ): ?int {
		$ids = get_posts(
			array(
				'post_type'   => Campaign::POST_TYPE,
				'post_status' => array( 'publish', 'future', 'draft', 'pending', 'private', 'auto-draft', 'trash' ),
				'numberposts' => 1,
				'fields'      => 'ids',
				'meta_key'    => Campaign::FORM_ID_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Rare lookup of one shortcode.
				'meta_value'  => $form_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Rare lookup of one shortcode.
			)
		);
		return array() === $ids ? null : (int) $ids[0];
	}

	/**
	 * Six random characters a-z and 0-9.
	 */
	public static function random_form_id(): string {
		$alphabet = 'abcdefghijklmnopqrstuvwxyz0123456789';
		$out      = '';
		for ( $i = 0; $i < 6; $i++ ) {
			$out .= $alphabet[ random_int( 0, 35 ) ];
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
		$id       = $this->original_id( $id ); // Translations share the original's settings.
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
		return self::decode( get_post_meta( $this->original_id( $id ), Campaign::META_KEY, true ) );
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
