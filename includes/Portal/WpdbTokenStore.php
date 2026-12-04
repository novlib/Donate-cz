<?php
/**
 * Portal tokens in the dcz_tokens table.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Portal;

use DonateCZ\Core\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Prepared queries only; single use is enforced by one conditional UPDATE,
 * so two parallel clicks on a link cannot both log in.
 */
final class WpdbTokenStore implements TokenStore {

	/**
	 * Constructor.
	 *
	 * @param \wpdb $db Database.
	 */
	public function __construct( private \wpdb $db ) {
	}

	/**
	 * Table name.
	 */
	private function table(): string {
		return Schema::table( $this->db->prefix, 'tokens' );
	}

	/**
	 * Stores a token hash.
	 *
	 * @param string $purpose    Purpose.
	 * @param string $hash       Token hash.
	 * @param int    $donor_id   Donor.
	 * @param string $expires_at UTC datetime.
	 * @param string $now        UTC datetime.
	 */
	public function insert( string $purpose, string $hash, int $donor_id, string $expires_at, string $now ): void {
		$this->db->insert(
			$this->table(),
			array(
				'purpose'    => $purpose,
				'token_hash' => $hash,
				'donor_id'   => $donor_id,
				'expires_at' => $expires_at,
				'created_at' => $now,
			),
			array( '%s', '%s', '%d', '%s', '%s' )
		);
	}

	/**
	 * Uses a single-use token.
	 *
	 * @param string $purpose Purpose.
	 * @param string $hash    Token hash.
	 * @param string $now     UTC datetime.
	 */
	public function consume( string $purpose, string $hash, string $now ): ?int {
		$table = $this->table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is whitelisted by Schema::table().
		$updated = $this->db->query( $this->db->prepare( "UPDATE {$table} SET used_at = %s WHERE purpose = %s AND token_hash = %s AND used_at IS NULL AND expires_at > %s", $now, $purpose, $hash, $now ) );
		if ( 1 !== $updated ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is whitelisted by Schema::table().
		$donor = $this->db->get_var( $this->db->prepare( "SELECT donor_id FROM {$table} WHERE purpose = %s AND token_hash = %s", $purpose, $hash ) );
		return null === $donor ? null : (int) $donor;
	}

	/**
	 * Donor of a valid token.
	 *
	 * @param string $purpose Purpose.
	 * @param string $hash    Token hash.
	 * @param string $now     UTC datetime.
	 */
	public function find( string $purpose, string $hash, string $now ): ?int {
		$table = $this->table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is whitelisted by Schema::table().
		$donor = $this->db->get_var( $this->db->prepare( "SELECT donor_id FROM {$table} WHERE purpose = %s AND token_hash = %s AND used_at IS NULL AND expires_at > %s", $purpose, $hash, $now ) );
		return null === $donor ? null : (int) $donor;
	}

	/**
	 * Deletes a token.
	 *
	 * @param string $hash Token hash.
	 */
	public function delete( string $hash ): void {
		$this->db->delete( $this->table(), array( 'token_hash' => $hash ), array( '%s' ) );
	}

	/**
	 * Deletes all tokens of a donor.
	 *
	 * @param int $donor_id Donor.
	 */
	public function delete_for_donor( int $donor_id ): void {
		$this->db->delete( $this->table(), array( 'donor_id' => $donor_id ), array( '%d' ) );
	}

	/**
	 * Deletes a donor's tokens of the given purposes (used or not).
	 *
	 * @param int          $donor_id Donor.
	 * @param list<string> $purposes Purposes.
	 */
	public function delete_purposes( int $donor_id, array $purposes ): void {
		foreach ( $purposes as $purpose ) {
			$this->db->delete(
				$this->table(),
				array(
					'donor_id' => $donor_id,
					'purpose'  => $purpose,
				),
				array( '%d', '%s' )
			);
		}
	}

	/**
	 * Deletes expired and used tokens.
	 *
	 * @param string $now UTC datetime.
	 */
	public function prune( string $now ): int {
		$table = $this->table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is whitelisted by Schema::table().
		return (int) $this->db->query( $this->db->prepare( "DELETE FROM {$table} WHERE expires_at <= %s OR used_at IS NOT NULL", $now ) );
	}
}
