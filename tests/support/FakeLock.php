<?php
/**
 * In-memory fake for unit tests.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Support;

use DonateCZ\Core\MigrationLock;

/**
 * Lock that can be made unavailable.
 */
final class FakeLock implements MigrationLock {

	public bool $available = true;
	public bool $held      = false;
	public int $releases   = 0;

	public function acquire(): bool {
		if ( ! $this->available || $this->held ) {
			return false;
		}
		$this->held = true;
		return true;
	}

	public function release(): void {
		$this->held = false;
		++$this->releases;
	}
}
