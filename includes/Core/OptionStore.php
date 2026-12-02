<?php
/**
 * Option storage abstraction.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Key/value storage (WordPress options in production, an array in unit tests).
 */
interface OptionStore {

	/**
	 * Reads a value.
	 *
	 * @param string $name     Option name.
	 * @param mixed  $fallback Value when the option does not exist.
	 * @return mixed
	 */
	public function get( string $name, mixed $fallback = null ): mixed;

	/**
	 * Writes a value.
	 *
	 * @param string $name     Option name.
	 * @param mixed  $value    Value.
	 * @param bool   $autoload Whether WordPress should autoload it.
	 */
	public function set( string $name, mixed $value, bool $autoload = true ): void;

	/**
	 * Deletes a value.
	 *
	 * @param string $name Option name.
	 */
	public function delete( string $name ): void;
}
