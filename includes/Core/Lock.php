<?php
/**
 * Mutual exclusion between simultaneous requests.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Core;

defined( 'ABSPATH' ) || exit;

/**
 * A named lock (MySQL GET_LOCK in production, in-memory in tests).
 */
interface Lock {

	/**
	 * Tries to take the lock.
	 */
	public function acquire(): bool;

	/**
	 * Releases the lock.
	 */
	public function release(): void;
}
