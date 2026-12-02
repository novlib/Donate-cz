<?php
/**
 * WordPress options implementation of OptionStore.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Stores values with the Options API.
 */
final class WpOptionStore implements OptionStore {

	/**
	 * Reads a value.
	 *
	 * @param string $name     Option name.
	 * @param mixed  $fallback Value when the option does not exist.
	 */
	public function get( string $name, mixed $fallback = null ): mixed {
		return get_option( $name, $fallback );
	}

	/**
	 * Writes a value.
	 *
	 * @param string $name     Option name.
	 * @param mixed  $value    Value.
	 * @param bool   $autoload Whether WordPress should autoload it.
	 */
	public function set( string $name, mixed $value, bool $autoload = true ): void {
		update_option( $name, $value, $autoload );
	}

	/**
	 * Deletes a value.
	 *
	 * @param string $name Option name.
	 */
	public function delete( string $name ): void {
		delete_option( $name );
	}
}
