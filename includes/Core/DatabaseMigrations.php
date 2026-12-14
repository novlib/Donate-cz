<?php
/**
 * The list of database migrations.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Core;

use DonateCZ\Campaigns\CampaignRepository;
use DonateCZ\Domain\Campaign;
use DonateCZ\Forms\FormSync;
use DonateCZ\Repositories\WpdbDonorStore;

defined( 'ABSPATH' ) || exit;

/**
 * Every schema change is a new numbered migration here. Migrations only go
 * forward and must be idempotent (dbDelta() is).
 */
final class DatabaseMigrations {

	/**
	 * Constructor.
	 *
	 * @param \wpdb $db Database.
	 */
	public function __construct( private \wpdb $db ) {
	}

	/**
	 * Migrations by version.
	 *
	 * @return array<int, callable(): void>
	 */
	public function all(): array {
		return array(
			1  => fn() => $this->create_tables(),
			2  => fn() => $this->create_tables(), // Adds dcz_rate_limits (M2).
			3  => fn() => $this->create_tables(), // Adds dcz_events.donation_id (M3).
			4  => fn() => $this->create_tables(), // Adds dcz_tokens (M4).
			5  => fn() => $this->create_tables(), // Adds dcz_order_numbers (M5).
			6  => fn() => $this->create_tables(), // Receipt numbering, snapshot and annual opt-in (M7).
			7  => fn() => $this->create_tables(), // Postponed donor anonymization (M8).
			8  => fn() => $this->create_tables(), // Report index on donations (mode, paid_at) (M8).
			9  => fn() => $this->create_tables(), // Failure reasons of donations, donor last name index (M8).
			10 => fn() => $this->fill_donor_summaries(), // Stored donor totals (M9, OPEN-QUESTIONS 49).
			11 => static fn() => self::campaign_draft_to_active(), // The post status decides whether a campaign is live (1.0.3).
			12 => static fn() => self::campaign_form_ids(), // Form IDs of [donate_cz_form] (1.0.8, OPEN-QUESTIONS 183).
			13 => function (): void {
				$this->create_tables(); // Adds dcz_donations.form_fields (1.0.8).
				self::campaign_forms( $this->content_writer() ); // Forms from blocks (1.0.8, OPEN-QUESTIONS 189).
			},
			// Autosaves from before the forms hold the old content (1.0.8, OPEN-QUESTIONS 192).
			14 => static fn() => self::campaign_autosaves(),
		);
	}

	/**
	 * Every campaign gets its form as blocks: the content of a 1.0.7
	 * campaign (its description) moves to the description field and the
	 * content becomes the form the campaign showed until now (owner's
	 * choice: convert all campaigns at once). Runs on every post status,
	 * translations included; converted campaigns are skipped.
	 *
	 * @param \Closure $write Writes a post content: fn( int $id, string $content ): void.
	 */
	public static function campaign_forms( \Closure $write ): void {
		$ids = get_posts(
			array(
				'post_type'   => Campaign::POST_TYPE,
				'post_status' => array( 'publish', 'future', 'draft', 'pending', 'private', 'trash' ),
				'numberposts' => -1,
				'orderby'     => 'ID',
				'order'       => 'ASC',
				'fields'      => 'ids',
			)
		);
		foreach ( $ids as $id ) {
			FormSync::convert( (int) $id, $write );
		}
	}

	/**
	 * Writes a post content directly: no revision, no save hooks and no
	 * content filters, which a migration must not trigger.
	 */
	private function content_writer(): \Closure {
		$db = $this->db;
		return static function ( int $id, string $content ) use ( $db ): void {
			// The new content is newer than any autosave: the editor must not offer to restore one.
			$db->update(
				$db->posts,
				array(
					'post_content'      => $content,
					'post_modified'     => current_time( 'mysql' ),
					'post_modified_gmt' => current_time( 'mysql', true ),
				),
				array( 'ID' => $id ),
				array( '%s', '%s', '%s' ),
				array( '%d' )
			);
			clean_post_cache( $id );
		};
	}

	/**
	 * Deletes the autosaves of all campaigns. Since the forms (migration 13)
	 * an autosave from before holds the old content, the campaign description:
	 * restoring it in the editor would replace the donation form.
	 */
	public static function campaign_autosaves(): void {
		$ids = get_posts(
			array(
				'post_type'   => Campaign::POST_TYPE,
				'post_status' => array( 'publish', 'future', 'draft', 'pending', 'private', 'trash' ),
				'numberposts' => -1,
				'fields'      => 'ids',
			)
		);
		foreach ( $ids as $id ) {
			FormSync::delete_autosaves( (int) $id );
		}
	}

	/**
	 * Campaigns stored with the old "draft" fundraising state get "active":
	 * whether a campaign is live is now decided by its post status only, so a
	 * published campaign is no longer shown as a draft. Other settings stay.
	 * Runs on campaigns in every post status, the trash included.
	 */
	public static function campaign_draft_to_active(): void {
		$ids = get_posts(
			array(
				'post_type'   => Campaign::POST_TYPE,
				'post_status' => array( 'publish', 'future', 'draft', 'pending', 'private', 'trash' ),
				'numberposts' => -1,
				'fields'      => 'ids',
			)
		);
		foreach ( $ids as $id ) {
			$raw  = get_post_meta( (int) $id, Campaign::META_KEY, true );
			$data = is_string( $raw ) && '' !== $raw ? json_decode( $raw, true, 8 ) : null;
			if ( ! is_array( $data ) || 'draft' !== ( $data['status'] ?? null ) ) {
				continue;
			}
			$data['status'] = 'active';
			update_post_meta( (int) $id, Campaign::META_KEY, wp_slash( (string) wp_json_encode( $data ) ) );
		}
	}

	/**
	 * Every existing campaign gets its form ID for [donate_cz_form id="…"].
	 * New campaigns get one when they are created (CampaignEditor). Campaigns
	 * in the trash get one too, so a restored campaign has its shortcode.
	 */
	public static function campaign_form_ids(): void {
		$repository = new CampaignRepository();
		$ids        = get_posts(
			array(
				'post_type'   => Campaign::POST_TYPE,
				'post_status' => array( 'publish', 'future', 'draft', 'pending', 'private', 'trash' ),
				'numberposts' => -1,
				'orderby'     => 'ID',
				'order'       => 'ASC',
				'fields'      => 'ids',
			)
		);
		foreach ( $ids as $id ) {
			$repository->ensure_form_id( (int) $id );
		}
	}

	/**
	 * Index for the donor list sorting and the first computation of the
	 * stored donor totals.
	 */
	public function fill_donor_summaries(): void {
		$this->create_tables();
		( new WpdbDonorStore( $this->db ) )->refresh_summary();
	}

	/**
	 * Creates or updates all tables and verifies that they exist.
	 *
	 * @throws \RuntimeException When a table is missing afterwards.
	 */
	public function create_tables(): void {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$statements = Schema::create_statements( $this->db->prefix, $this->db->get_charset_collate() );
		foreach ( $statements as $sql ) {
			dbDelta( $sql );
		}

		foreach ( array_keys( $statements ) as $table ) {
			$name = Schema::table( $this->db->prefix, $table );
			if ( $name !== $this->db->get_var( $this->db->prepare( 'SHOW TABLES LIKE %s', $this->db->esc_like( $name ) ) ) ) {
				throw new \RuntimeException( sprintf( 'Table %s could not be created: %s', $name, $this->db->last_error ) );
			}
		}

		Capabilities::install();
	}
}
