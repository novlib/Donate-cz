<?php
/**
 * In-memory fake for unit tests.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Support;

use DonateCZ\Core\OptionStore;

/**
 * OptionStore backed by an array.
 */
final class ArrayOptionStore implements OptionStore {

	/** @var array<string, mixed> */
	public array $values = array();

	/** @var array<string, bool> */
	public array $autoload = array();

	public function get( string $name, mixed $fallback = null ): mixed {
		return array_key_exists( $name, $this->values ) ? $this->values[ $name ] : $fallback;
	}

	public function set( string $name, mixed $value, bool $autoload = true ): void {
		$this->values[ $name ]   = $value;
		$this->autoload[ $name ] = $autoload;
	}

	public function delete( string $name ): void {
		unset( $this->values[ $name ], $this->autoload[ $name ] );
	}
}
