<?php
/**
 * $wpdb implementation of TableWriter.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Writes to {prefix}dcz_* tables. Table names come from a whitelist.
 */
final class WpdbTableWriter implements TableWriter {

	/**
	 * Constructor.
	 *
	 * @param \wpdb $db Database.
	 */
	public function __construct( private \wpdb $db ) {
	}

	/**
	 * Inserts a row.
	 *
	 * @param string                         $table Table name without prefixes.
	 * @param array<string, int|string|null> $row   Column values.
	 */
	public function insert( string $table, array $row ): void {
		$this->db->insert( Schema::table( $this->db->prefix, $table ), $row );
	}

	/**
	 * Deletes rows older than the given time.
	 *
	 * @param string $table  Table name without prefixes.
	 * @param string $before UTC time.
	 */
	public function delete_older_than( string $table, string $before ): int {
		$name = Schema::table( $this->db->prefix, $table );
		// Table name is whitelisted by Schema::table(); the value is prepared.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$deleted = $this->db->query( $this->db->prepare( "DELETE FROM `{$name}` WHERE created_at < %s LIMIT 10000", $before ) );
		return is_int( $deleted ) ? $deleted : 0;
	}
}
