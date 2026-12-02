<?php
/**
 * Rate limit counters in the dcz_rate_limits table.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Security;

use DonateCZ\Core\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * One INSERT ... ON DUPLICATE KEY UPDATE per hit, so concurrent requests
 * cannot both pass a limit (transients are not atomic).
 */
final class WpdbCounterStore implements CounterStore {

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
		return Schema::table( $this->db->prefix, 'rate_limits' );
	}

	/**
	 * Increments atomically.
	 *
	 * @param string $key        Bucket key.
	 * @param int    $expires_at Window end for a new window.
	 * @param int    $now        Unix time.
	 */
	public function increment( string $key, int $expires_at, int $now ): int {
		$table = $this->table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is whitelisted by Schema::table().
		$this->db->query( $this->db->prepare( "INSERT INTO {$table} (bucket_key, hits, expires_at) VALUES (%s, 1, %d) ON DUPLICATE KEY UPDATE hits = IF(expires_at <= %d, 1, hits + 1), expires_at = IF(expires_at <= %d, VALUES(expires_at), expires_at)", $key, $expires_at, $now, $now ) );
		return $this->get( $key, $now );
	}

	/**
	 * Reads a counter.
	 *
	 * @param string $key Bucket key.
	 * @param int    $now Unix time.
	 */
	public function get( string $key, int $now ): int {
		$table = $this->table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is whitelisted by Schema::table().
		return (int) $this->db->get_var( $this->db->prepare( "SELECT hits FROM {$table} WHERE bucket_key = %s AND expires_at > %d", $key, $now ) );
	}

	/**
	 * Deletes expired counters.
	 *
	 * @param int $now Unix time.
	 */
	public function prune( int $now ): int {
		$table = $this->table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is whitelisted by Schema::table().
		return (int) $this->db->query( $this->db->prepare( "DELETE FROM {$table} WHERE expires_at <= %d", $now ) );
	}
}
