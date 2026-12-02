<?php
/**
 * Append-only table access used by the logs.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Minimal storage for log-like tables.
 */
interface TableWriter {

	/**
	 * Inserts a row into a plugin table.
	 *
	 * @param string                         $table Table name without prefixes, e.g. "log".
	 * @param array<string, int|string|null> $row   Column values.
	 */
	public function insert( string $table, array $row ): void;

	/**
	 * Deletes rows whose created_at is older than the given UTC time.
	 *
	 * @param string $table  Table name without prefixes.
	 * @param string $before UTC time "Y-m-d H:i:s".
	 * @return int Deleted rows.
	 */
	public function delete_older_than( string $table, string $before ): int;
}
