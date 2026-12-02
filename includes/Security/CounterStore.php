<?php
/**
 * Storage of rate limit counters.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Atomic fixed-window counters.
 */
interface CounterStore {

	/**
	 * Increments a counter and returns the new value. A counter whose window
	 * has expired starts again at 1.
	 *
	 * @param string $key        Bucket key (already hashed).
	 * @param int    $expires_at Unix time when a new window ends.
	 * @param int    $now        Unix time.
	 */
	public function increment( string $key, int $expires_at, int $now ): int;

	/**
	 * Current value of a counter (0 when missing or expired).
	 *
	 * @param string $key Bucket key.
	 * @param int    $now Unix time.
	 */
	public function get( string $key, int $now ): int;

	/**
	 * Deletes expired counters.
	 *
	 * @param int $now Unix time.
	 * @return int Deleted rows.
	 */
	public function prune( int $now ): int;
}
