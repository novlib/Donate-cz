<?php
/**
 * In-memory named locks.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Support;

use DonateCZ\Core\Lock;

/**
 * Lock shared through a static registry, so two instances with the same name
 * exclude each other like GET_LOCK() does.
 */
final class MemoryLock implements Lock {

	/** @var array<string, bool> */
	public static array $held = array();

	/** @var list<string> */
	public static array $taken = array();

	public function __construct( private string $name ) {
	}

	public function acquire(): bool {
		if ( isset( self::$held[ $this->name ] ) ) {
			return false;
		}
		self::$held[ $this->name ] = true;
		self::$taken[]             = $this->name;
		return true;
	}

	public function release(): void {
		unset( self::$held[ $this->name ] );
	}
}
