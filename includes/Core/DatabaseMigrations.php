<?php
/**
 * The list of database migrations.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Core;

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
		);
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
