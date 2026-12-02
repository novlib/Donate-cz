<?php
/**
 * Lock against concurrent migrations.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Mutual exclusion between simultaneous requests.
 */
interface MigrationLock {

	/**
	 * Tries to take the lock without waiting.
	 */
	public function acquire(): bool;

	/**
	 * Releases the lock.
	 */
	public function release(): void;
}
