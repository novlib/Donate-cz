<?php
/**
 * In-memory fake for unit tests.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Support;

use DonateCZ\Core\TableWriter;

/**
 * TableWriter that keeps rows in memory.
 */
final class MemoryTableWriter implements TableWriter {

	/** @var array<string, list<array<string, int|string|null>>> */
	public array $rows = array();

	public bool $fail = false;

	public function insert( string $table, array $row ): void {
		if ( $this->fail ) {
			throw new \RuntimeException( 'Database is down.' );
		}
		$this->rows[ $table ][] = $row;
	}

	public function delete_older_than( string $table, string $before ): int {
		$kept    = array();
		$deleted = 0;
		foreach ( $this->rows[ $table ] ?? array() as $row ) {
			if ( (string) $row['created_at'] < $before ) {
				++$deleted;
			} else {
				$kept[] = $row;
			}
		}
		$this->rows[ $table ] = $kept;
		return $deleted;
	}
}
