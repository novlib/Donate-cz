<?php
/**
 * In-memory rate limit counters.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Support;

use DonateCZ\Security\CounterStore;

/**
 * Same semantics as WpdbCounterStore.
 */
final class MemoryCounterStore implements CounterStore {

	/** @var array<string, array{hits: int, expires_at: int}> */
	public array $rows = array();

	public function increment( string $key, int $expires_at, int $now ): int {
		if ( ! isset( $this->rows[ $key ] ) || $this->rows[ $key ]['expires_at'] <= $now ) {
			$this->rows[ $key ] = array(
				'hits'       => 0,
				'expires_at' => $expires_at,
			);
		}
		return ++$this->rows[ $key ]['hits'];
	}

	public function get( string $key, int $now ): int {
		return isset( $this->rows[ $key ] ) && $this->rows[ $key ]['expires_at'] > $now ? $this->rows[ $key ]['hits'] : 0;
	}

	public function prune( int $now ): int {
		$before     = count( $this->rows );
		$this->rows = array_filter( $this->rows, static fn( array $row ): bool => $row['expires_at'] > $now );
		return $before - count( $this->rows );
	}
}
